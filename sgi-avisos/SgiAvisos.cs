// SGI Avisos — app de bandeja do Windows que avisa as pendências do SGI Redentor
// (as mesmas do sino do painel). Entra uma vez com usuário e senha do SGI e guarda
// só a chave do app (protegida pelo Windows, por usuário). Consulta o painel a cada
// minuto e mostra uma notificação para cada pendência nova; clicar abre o SGI.
// Compila com o csc do .NET Framework 4 (C# 5) que já vem no Windows: veja build.ps1.
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.IO;
using System.Net;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("SGI Avisos")]
[assembly: AssemblyDescription("SGI Avisos")]
[assembly: AssemblyProduct("SGI Avisos")]
[assembly: AssemblyCompany("AV Redentor")]
[assembly: AssemblyVersion("1.1.0.0")]
[assembly: AssemblyFileVersion("1.1.0.0")]

static class Programa
{
    public const string Versao = "1.1.0";
    public const string Nome = "SGI Avisos";
    public const string ServidorPadrao = "https://sgi.redentorhub.com.br";
    public const string ChaveRun = @"Software\Microsoft\Windows\CurrentVersion\Run";
    public const string ChaveDesinstalar = @"Software\Microsoft\Windows\CurrentVersion\Uninstall\SGIAvisos";

    public static string Pasta
    {
        get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), Nome); }
    }

    [STAThread]
    static int Main(string[] args)
    {
        string servidor = null;
        foreach (string a in args)
        {
            if (a.StartsWith("--servidor=")) servidor = a.Substring(11).Trim().TrimEnd('/');
            if (a.StartsWith("--gerar-icone=")) { Icone.SalvarIco(a.Substring(14)); return 0; }
            if (a == "--desinstalar") return Instalacao.Desinstalar();
        }
        // Atalho "SGI Redentor": abre o sistema inteiro numa janela própria e
        // garante que os avisos estão ligados.
        bool abrir = Array.IndexOf(args, "--abrir") >= 0;

        bool primeiro;
        using (Mutex m = new Mutex(true, "Local\\SGI-Avisos-Redentor", out primeiro))
        {
            EventWaitHandle mostrar = new EventWaitHandle(false, EventResetMode.AutoReset, "Local\\SGI-Avisos-Redentor-Mostrar");
            EventWaitHandle pedeAbrir = new EventWaitHandle(false, EventResetMode.AutoReset, "Local\\SGI-Avisos-Redentor-Abrir");
            if (!primeiro)
            {
                // Já está aberto: a cópia aberta (que tem o login) abre o SGI ou se mostra.
                if (abrir) pedeAbrir.Set(); else mostrar.Set();
                return 0;
            }
            try { ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072 | (SecurityProtocolType)12288; }
            catch { ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072; }
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.Run(new Bandeja(servidor, mostrar, pedeAbrir, abrir));
            GC.KeepAlive(m);
        }
        return 0;
    }

    // Abre o SGI como app: janela própria do Edge (vem em todo Windows 10/11) ou do
    // Chrome, sem barra de endereço. Sem nenhum dos dois, abre no navegador padrão.
    public static void AbrirSgi(string url)
    {
        string nav = AcharNavegador("msedge.exe") ?? AcharNavegador("chrome.exe");
        try
        {
            if (nav != null) Process.Start(nav, "--app=\"" + url + "\"");
            else Process.Start(url);
        }
        catch (Exception ex)
        {
            try { Process.Start(url); }
            catch { MessageBox.Show("Não consegui abrir o SGI: " + ex.Message, Nome); }
        }
    }

    static string AcharNavegador(string exe)
    {
        foreach (RegistryKey raiz in new RegistryKey[] { Registry.CurrentUser, Registry.LocalMachine })
        {
            try
            {
                using (RegistryKey k = raiz.OpenSubKey(@"Software\Microsoft\Windows\CurrentVersion\App Paths\" + exe))
                {
                    string p = k == null ? null : k.GetValue("") as string;
                    if (!string.IsNullOrEmpty(p) && File.Exists(p.Trim('"'))) return p.Trim('"');
                }
            }
            catch { }
        }
        return null;
    }

    public static void Log(string texto)
    {
        try
        {
            Directory.CreateDirectory(Pasta);
            string arq = Path.Combine(Pasta, "avisos.log");
            if (File.Exists(arq) && new FileInfo(arq).Length > 512 * 1024) File.Delete(arq);
            File.AppendAllText(arq, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + texto + Environment.NewLine, Encoding.UTF8);
        }
        catch { }
    }
}

// ───────────── Configuração (em %APPDATA%\SGI Avisos\config.json) ─────────────
class Config
{
    public string Servidor = Programa.ServidorPadrao;
    public string ChaveProtegida = "";   // DPAPI, só este usuário do Windows abre
    public string Nome = "";
    public string Usuario = "";
    public List<string> Vistas = new List<string>();

    static string Arquivo { get { return Path.Combine(Programa.Pasta, "config.json"); } }

    public static Config Ler()
    {
        Config c = new Config();
        try
        {
            if (!File.Exists(Arquivo)) return c;
            Dictionary<string, object> d = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(File.ReadAllText(Arquivo, Encoding.UTF8));
            c.Servidor = Txt(d, "servidor", Programa.ServidorPadrao);
            c.ChaveProtegida = Txt(d, "chave", "");
            c.Nome = Txt(d, "nome", "");
            c.Usuario = Txt(d, "usuario", "");
            object v;
            if (d.TryGetValue("vistas", out v) && v is System.Collections.ArrayList)
                foreach (object o in (System.Collections.ArrayList)v) c.Vistas.Add(Convert.ToString(o));
        }
        catch (Exception ex) { Programa.Log("config ilegível: " + ex.Message); }
        return c;
    }

    public void Salvar()
    {
        try
        {
            Directory.CreateDirectory(Programa.Pasta);
            Dictionary<string, object> d = new Dictionary<string, object>();
            d["servidor"] = Servidor; d["chave"] = ChaveProtegida; d["nome"] = Nome; d["usuario"] = Usuario; d["vistas"] = Vistas;
            string tmp = Arquivo + ".tmp";
            File.WriteAllText(tmp, new JavaScriptSerializer().Serialize(d), Encoding.UTF8);
            if (File.Exists(Arquivo)) File.Delete(Arquivo);
            File.Move(tmp, Arquivo);
        }
        catch (Exception ex) { Programa.Log("não salvou a config: " + ex.Message); }
    }

    public string Chave
    {
        get
        {
            if (string.IsNullOrEmpty(ChaveProtegida)) return null;
            try { return Encoding.UTF8.GetString(ProtectedData.Unprotect(Convert.FromBase64String(ChaveProtegida), null, DataProtectionScope.CurrentUser)); }
            catch { return null; }
        }
        set
        {
            ChaveProtegida = string.IsNullOrEmpty(value) ? "" :
                Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(value), null, DataProtectionScope.CurrentUser));
        }
    }

    public static string Txt(Dictionary<string, object> d, string k, string padrao)
    {
        object v;
        return d != null && d.TryGetValue(k, out v) && v != null ? Convert.ToString(v) : padrao;
    }
}

// ───────────── Conversa com o sgi.php ─────────────
class SgiErroApi : Exception
{
    public bool SessaoCaiu;
    public SgiErroApi(string m, bool sessaoCaiu) : base(m) { SessaoCaiu = sessaoCaiu; }
}

static class Api
{
    public static Dictionary<string, object> Post(string servidor, string acao, string chave, Dictionary<string, object> corpo)
    {
        HttpWebRequest r = (HttpWebRequest)WebRequest.Create(servidor.TrimEnd('/') + "/sgi.php?action=" + Uri.EscapeDataString(acao));
        r.Method = "POST";
        r.ContentType = "application/json";
        r.Timeout = 20000;
        r.ReadWriteTimeout = 20000;
        r.UserAgent = "SGI-Avisos/" + Programa.Versao;
        if (chave != null) r.Headers["X-SGI-App"] = chave;
        byte[] b = Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(corpo ?? new Dictionary<string, object>()));
        r.ContentLength = b.Length;
        using (Stream s = r.GetRequestStream()) s.Write(b, 0, b.Length);

        HttpWebResponse resp;
        try { resp = (HttpWebResponse)r.GetResponse(); }
        catch (WebException ex)
        {
            resp = ex.Response as HttpWebResponse;
            if (resp == null) throw new Exception("Sem conexão com o SGI (" + ex.Status + ").");
        }
        string texto; int codigo = (int)resp.StatusCode;
        using (resp) using (StreamReader sr = new StreamReader(resp.GetResponseStream(), Encoding.UTF8)) texto = sr.ReadToEnd();

        Dictionary<string, object> j;
        try { j = new JavaScriptSerializer { MaxJsonLength = 16 * 1024 * 1024 }.Deserialize<Dictionary<string, object>>(texto); }
        catch { j = null; }
        if (j == null) throw new Exception("Resposta inesperada do servidor (HTTP " + codigo + ").");
        if (!(j.ContainsKey("ok") && j["ok"] is bool && (bool)j["ok"]))
        {
            bool caiu = j.ContainsKey("sessao") && j["sessao"] is bool && !(bool)j["sessao"];
            throw new SgiErroApi(Config.Txt(j, "erro", "Falha no SGI."), caiu);
        }
        return j;
    }
}

// ───────────── Pendências (as mesmas do sino, apps/sgi.html: itensMinhas) ─────────────
class Pendencia
{
    public string Chave, Titulo, Detalhe, Prazo;
    public bool Agenda;

    public bool Vencida
    {
        get { return !Agenda && !string.IsNullOrEmpty(Prazo) && string.CompareOrdinal(Prazo, DateTime.Today.ToString("yyyy-MM-dd")) < 0; }
    }

    public string PrazoTexto
    {
        get
        {
            DateTime d;
            if (string.IsNullOrEmpty(Prazo) || !DateTime.TryParseExact(Prazo.Length > 10 ? Prazo.Substring(0, 10) : Prazo, "yyyy-MM-dd", null, System.Globalization.DateTimeStyles.None, out d)) return "";
            return (Agenda ? "Data: " : (Vencida ? "Venceu em " : "Prazo: ")) + d.ToString("dd/MM/yyyy");
        }
    }

    static List<Dictionary<string, object>> Lista(Dictionary<string, object> m, string k)
    {
        List<Dictionary<string, object>> l = new List<Dictionary<string, object>>();
        object v;
        if (m != null && m.TryGetValue(k, out v) && v is System.Collections.ArrayList)
            foreach (object o in (System.Collections.ArrayList)v)
                if (o is Dictionary<string, object>) l.Add((Dictionary<string, object>)o);
        return l;
    }

    static string T(Dictionary<string, object> d, string k) { return Config.Txt(d, k, ""); }

    static void Add(List<Pendencia> l, string tipo, string id, string titulo, string detalhe, string prazo, bool agenda)
    {
        Pendencia p = new Pendencia();
        p.Chave = tipo + id + "|" + titulo; p.Titulo = titulo; p.Detalhe = detalhe; p.Prazo = prazo ?? ""; p.Agenda = agenda;
        l.Add(p);
    }

    public static List<Pendencia> DoPainel(Dictionary<string, object> painel)
    {
        List<Pendencia> l = new List<Pendencia>();
        object mo; painel.TryGetValue("minhas", out mo);
        Dictionary<string, object> m = mo as Dictionary<string, object>;
        foreach (var d in Lista(m, "aprovar"))
            Add(l, "doc", T(d, "id"), T(d, "acao") + " · " + T(d, "codigo") + (T(d, "versao") != "" ? " rev. " + T(d, "versao") : ""), T(d, "titulo"), T(d, "prazo"), false);
        foreach (var o in Lista(m, "verificar"))
            Add(l, "oc", T(o, "id"), "Verificar eficácia · " + T(o, "numero"), T(o, "titulo"), "", false);
        foreach (var a in Lista(m, "acoes"))
            Add(l, "acao", T(a, "id"), T(a, "descricao"), "Ação da " + T(a, "numero") + " · " + T(a, "titulo"), T(a, "prazo"), false);
        foreach (var o in Lista(m, "ocorrencias"))
            Add(l, "oc", T(o, "id"), T(o, "numero") + " · " + T(o, "titulo"), "Você é o responsável", T(o, "prazo"), false);
        foreach (var d in Lista(m, "ciencia"))
            Add(l, "cie", T(d, "id"), "Ler e dar ciência · " + T(d, "codigo"), T(d, "titulo") + " · rev. " + T(d, "versao_vigente"), "", false);
        foreach (var x in Lista(m, "registros"))
            Add(l, "reg", T(x, "id"), T(x, "acao") + " · " + T(x, "numero"), T(x, "titulo"), T(x, "prazo"), T(x, "aviso").ToLower() == "true");
        l.Sort(delegate(Pendencia a, Pendencia b)
        {
            return string.CompareOrdinal(a.Prazo == "" ? "9" : a.Prazo, b.Prazo == "" ? "9" : b.Prazo);
        });
        return l;
    }
}

// ───────────── A bandeja ─────────────
class Bandeja : ApplicationContext
{
    Config cfg;
    NotifyIcon icone = new NotifyIcon();
    ContextMenuStrip menu = new ContextMenuStrip();
    ToolStripMenuItem miCabeca, miPend, miEntrar, miSairConta, miIniciar;
    System.Windows.Forms.Timer relogio = new System.Windows.Forms.Timer();
    System.Windows.Forms.Timer filaRelogio = new System.Windows.Forms.Timer();
    Queue<string[]> fila = new Queue<string[]>();
    Control sync = new Control();
    List<Pendencia> atuais = new List<Pendencia>();
    bool consultando, primeira = true, semConexao;
    int falhasSeguidas;
    FormEntrar telaEntrar;
    IntPtr iconeAtual = IntPtr.Zero;

    public Bandeja(string servidor, EventWaitHandle mostrar, EventWaitHandle pedeAbrir, bool abrir)
    {
        sync.CreateControl();
        cfg = Config.Ler();
        if (servidor != null && servidor != cfg.Servidor) { cfg.Servidor = servidor; cfg.Salvar(); }

        miCabeca = new ToolStripMenuItem("SGI Redentor") { Enabled = false };
        miPend = new ToolStripMenuItem("Pendências");
        miEntrar = new ToolStripMenuItem("Entrar...", null, delegate { AbrirEntrar(); });
        miSairConta = new ToolStripMenuItem("Sair da conta", null, delegate { SairDaConta(); });
        miIniciar = new ToolStripMenuItem("Iniciar com o Windows", null, delegate { AlternarIniciar(); });
        menu.Items.Add(miCabeca);
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add(miPend);
        menu.Items.Add(new ToolStripMenuItem("Abrir o SGI", null, delegate { AbrirSgi(); }) { Font = new Font(menu.Font, FontStyle.Bold) });
        menu.Items.Add(new ToolStripMenuItem("Verificar agora", null, delegate { Verificar(); }));
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add(miEntrar);
        menu.Items.Add(miSairConta);
        menu.Items.Add(miIniciar);
        menu.Items.Add(new ToolStripMenuItem("Fechar o SGI Avisos", null, delegate { Fechar(); }));
        menu.Opening += delegate { miIniciar.Checked = Instalacao.IniciaComWindows(); };

        icone.ContextMenuStrip = menu;
        icone.DoubleClick += delegate { AbrirSgi(); };
        icone.BalloonTipClicked += delegate { AbrirSgi(); };
        icone.Visible = true;

        relogio.Interval = 60 * 1000;
        relogio.Tick += delegate { Verificar(); };
        filaRelogio.Interval = 7000;
        filaRelogio.Tick += delegate { MostrarProximo(); };

        // Outra cópia aberta pediu para mostrar: abre o login ou o resumo.
        ThreadPool.RegisterWaitForSingleObject(mostrar, delegate
        {
            sync.BeginInvoke((MethodInvoker)delegate
            {
                if (cfg.Chave == null) AbrirEntrar();
                else Avisar("SGI Avisos está ligado", Resumo(), false, true);
            });
        }, null, -1, false);
        // Atalho "SGI Redentor" clicado com o app já aberto.
        ThreadPool.RegisterWaitForSingleObject(pedeAbrir, delegate
        {
            sync.BeginInvoke((MethodInvoker)delegate { if (cfg.Chave == null) AbrirEntrar(); else AbrirSgi(); });
        }, null, -1, false);

        Desenhar();
        if (cfg.Chave == null) AbrirEntrar();
        else { relogio.Start(); Verificar(); if (abrir) AbrirSgi(); }
    }

    string Resumo()
    {
        if (semConexao) return "Sem conexão com o SGI. Tentando de novo a cada minuto.";
        int n = atuais.Count, nv = atuais.FindAll(delegate(Pendencia p) { return p.Vencida; }).Count;
        if (n == 0) return "Nada esperando por você.";
        return n + (n == 1 ? " pendência" : " pendências") + " com você" + (nv > 0 ? ", " + nv + (nv == 1 ? " vencida" : " vencidas") : "") + ".";
    }

    void Desenhar()
    {
        bool logado = cfg.Chave != null;
        int n = atuais.Count, nv = atuais.FindAll(delegate(Pendencia p) { return p.Vencida; }).Count;
        Bitmap bmp = Icone.Desenhar(32, logado && !semConexao ? n : 0, nv > 0, !logado || semConexao);
        IntPtr h = bmp.GetHicon();
        icone.Icon = Icon.FromHandle(h);
        if (iconeAtual != IntPtr.Zero) Icone.DestroyIcon(iconeAtual);
        iconeAtual = h;
        bmp.Dispose();

        string dica = !logado ? "SGI Avisos — entre para receber os avisos" : "SGI Avisos — " + Resumo();
        icone.Text = dica.Length > 63 ? dica.Substring(0, 62) + "…" : dica;

        miCabeca.Text = logado ? "SGI Redentor · " + (cfg.Nome != "" ? cfg.Nome : cfg.Usuario) : "SGI Redentor · não conectado";
        miEntrar.Visible = !logado;
        miSairConta.Visible = logado;
        miPend.Visible = logado;
        miPend.Text = "Pendências (" + n + ")";
        miPend.DropDownItems.Clear();
        if (n == 0) miPend.DropDownItems.Add(new ToolStripMenuItem(semConexao ? "Sem conexão com o SGI" : "Nada esperando por você.") { Enabled = false });
        for (int i = 0; i < n && i < 20; i++)
        {
            Pendencia p = atuais[i];
            string t = p.Titulo + (p.PrazoTexto != "" ? "  —  " + p.PrazoTexto : "");
            ToolStripMenuItem it = new ToolStripMenuItem(t.Length > 90 ? t.Substring(0, 89) + "…" : t, null, delegate { AbrirSgi(); });
            it.ToolTipText = p.Detalhe;
            if (p.Vencida) it.ForeColor = Color.FromArgb(185, 28, 28);
            miPend.DropDownItems.Add(it);
        }
        if (n > 20) miPend.DropDownItems.Add(new ToolStripMenuItem("E mais " + (n - 20) + " no SGI...", null, delegate { AbrirSgi(); }));
    }

    void Verificar()
    {
        string chave = cfg.Chave;
        if (chave == null || consultando) return;
        consultando = true;
        string servidor = cfg.Servidor;
        ThreadPool.QueueUserWorkItem(delegate
        {
            Dictionary<string, object> painel = null; Exception erro = null;
            try { painel = Api.Post(servidor, "painel", chave, null); }
            catch (Exception ex) { erro = ex; }
            sync.BeginInvoke((MethodInvoker)delegate { consultando = false; Recebeu(painel, erro); });
        });
    }

    void Recebeu(Dictionary<string, object> painel, Exception erro)
    {
        if (erro != null)
        {
            SgiErroApi e = erro as SgiErroApi;
            if (e != null && e.SessaoCaiu)
            {
                Programa.Log("chave recusada: " + e.Message);
                cfg.Chave = null; cfg.Salvar(); atuais.Clear(); relogio.Stop(); Desenhar();
                Avisar("Entre novamente no SGI Avisos", "Sua conexão do app expirou. Clique aqui para entrar.", false, false);
                AbrirEntrar();
                return;
            }
            falhasSeguidas++;
            if (falhasSeguidas == 1 || falhasSeguidas % 30 == 0) Programa.Log("falha ao consultar: " + erro.Message);
            if (falhasSeguidas >= 3 && !semConexao) { semConexao = true; Desenhar(); }
            return;
        }
        falhasSeguidas = 0;
        semConexao = false;
        List<Pendencia> lista = Pendencia.DoPainel(painel);
        HashSet<string> antes = new HashSet<string>(cfg.Vistas);
        bool tinhaVistas = cfg.Vistas.Count > 0 || !primeira;
        List<Pendencia> novas = lista.FindAll(delegate(Pendencia p) { return !antes.Contains(p.Chave); });
        atuais = lista;
        cfg.Vistas = lista.ConvertAll(delegate(Pendencia p) { return p.Chave; });
        cfg.Salvar();
        Desenhar();

        if (primeira)
        {
            // Ao ligar (ou ao entrar): um resumo do que está com a pessoa, como a tela de abertura do SGI.
            primeira = false;
            if (lista.Count > 0)
            {
                int nv = lista.FindAll(delegate(Pendencia p) { return p.Vencida; }).Count;
                string extra = tinhaVistas && novas.Count > 0 ? " " + novas.Count + (novas.Count == 1 ? " nova." : " novas.") : "";
                Avisar(nv > 0 ? "Você tem pendências vencidas no SGI" : "Pendências no SGI", Resumo() + extra + " Clique para abrir.", nv > 0, false);
            }
            return;
        }
        if (novas.Count == 0) return;
        if (novas.Count > 3)
        {
            Avisar(novas.Count + " pendências novas no SGI", string.Join("\n", novas.GetRange(0, 3).ConvertAll(delegate(Pendencia p) { return "• " + p.Titulo; }).ToArray()) + "\n...", false, false);
            return;
        }
        foreach (Pendencia p in novas)
            Avisar(p.Titulo, p.Detalhe + (p.PrazoTexto != "" ? "\n" + p.PrazoTexto : ""), p.Vencida, false);
    }

    // Notificação do Windows. Uma de cada vez, com intervalo, para não engolir nenhuma.
    void Avisar(string titulo, string texto, bool urgente, bool agora)
    {
        Programa.Log("aviso: " + titulo + " | " + texto.Replace("\n", " / "));
        string[] a = new string[] { titulo, texto, urgente ? "1" : "0" };
        if (agora) { fila.Clear(); filaRelogio.Stop(); }
        fila.Enqueue(a);
        if (!filaRelogio.Enabled) MostrarProximo();
    }

    void MostrarProximo()
    {
        if (fila.Count == 0) { filaRelogio.Stop(); return; }
        string[] a = fila.Dequeue();
        string t = a[0].Length > 63 ? a[0].Substring(0, 62) + "…" : a[0];
        string x = a[1].Length > 250 ? a[1].Substring(0, 249) + "…" : a[1];
        icone.ShowBalloonTip(10000, t, x == "" ? " " : x, a[2] == "1" ? ToolTipIcon.Warning : ToolTipIcon.Info);
        filaRelogio.Start();
    }

    // Abre o SGI numa janela própria já logado: pede ao servidor um link de entrada
    // de uso único (1 minuto) com a chave do app. Sem ele, abre na tela de entrar.
    void AbrirSgi()
    {
        string chave = cfg.Chave, servidor = cfg.Servidor.TrimEnd('/');
        ThreadPool.QueueUserWorkItem(delegate
        {
            string url = servidor + "/apps/sgi.html?pc=1";
            if (chave != null)
            {
                try
                {
                    string t = Config.Txt(Api.Post(servidor, "app_abrir", chave, null), "t", "");
                    if (t != "") url = servidor + "/sgi.php?action=app_sessao&t=" + t;
                }
                catch (Exception ex) { Programa.Log("sem link de entrada: " + ex.Message); }
            }
            Programa.AbrirSgi(url);
        });
    }

    void AbrirEntrar()
    {
        if (telaEntrar != null && !telaEntrar.IsDisposed) { telaEntrar.Activate(); return; }
        telaEntrar = new FormEntrar(cfg.Servidor, cfg.Usuario);
        telaEntrar.Entrou += delegate(string servidor, string usuario, string chave, string nome)
        {
            cfg.Servidor = servidor; cfg.Usuario = usuario; cfg.Nome = nome; cfg.Chave = chave;
            cfg.Vistas.Clear(); cfg.Salvar();
            Programa.Log("entrou como " + usuario + " em " + servidor);
            primeira = true; semConexao = false; falhasSeguidas = 0;
            Desenhar();
            relogio.Start();
            Verificar();
            Avisar("SGI Redentor pronto", "O atalho SGI Redentor abre o sistema já logado. Os avisos das suas pendências chegam aqui, perto do relógio.", false, false);
            AbrirSgi();
        };
        telaEntrar.Show();
        telaEntrar.Activate();
    }

    void SairDaConta()
    {
        if (MessageBox.Show("Sair da conta neste computador? Os avisos param até você entrar de novo.", Programa.Nome,
            MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) return;
        string chave = cfg.Chave, servidor = cfg.Servidor;
        ThreadPool.QueueUserWorkItem(delegate { try { Api.Post(servidor, "app_sair", chave, null); } catch { } });
        cfg.Chave = null; cfg.Vistas.Clear(); cfg.Salvar();
        atuais.Clear(); relogio.Stop(); primeira = true;
        Desenhar();
        AbrirEntrar();
    }

    void AlternarIniciar()
    {
        Instalacao.DefinirIniciar(!Instalacao.IniciaComWindows());
    }

    void Fechar()
    {
        icone.Visible = false;
        icone.Dispose();
        ExitThread();
    }
}

// ───────────── Tela de entrada ─────────────
class FormEntrar : Form
{
    public delegate void EntrouHandler(string servidor, string usuario, string chave, string nome);
    public event EntrouHandler Entrou;
    TextBox txUsuario = new TextBox(), txSenha = new TextBox(), txServidor = new TextBox();
    Button btEntrar = new Button();
    Label lbStatus = new Label();

    public FormEntrar(string servidor, string usuario)
    {
        Text = "SGI Avisos — Entrar";
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = false; MinimizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;
        ClientSize = new Size(380, 318);
        Font = new Font("Segoe UI", 9.5f);
        BackColor = Color.White;
        ShowInTaskbar = true;
        TopMost = true;
        try { Icon = Icon.FromHandle(Icone.Desenhar(32, 0, false, false).GetHicon()); } catch { }

        Panel faixa = new Panel { Dock = DockStyle.Top, Height = 64, BackColor = Icone.Azul };
        Label tit = new Label { Text = "SGI Redentor", ForeColor = Color.White, Font = new Font("Segoe UI Semibold", 14f), AutoSize = true, Location = new Point(20, 10) };
        Label sub = new Label { Text = "Avisos das suas pendências no Windows", ForeColor = Color.FromArgb(220, 230, 245), AutoSize = true, Location = new Point(22, 38) };
        faixa.Controls.Add(tit); faixa.Controls.Add(sub);
        Controls.Add(faixa);

        int y = 80;
        Controls.Add(new Label { Text = "Use o mesmo usuário (ou e-mail) e senha do SGI.", AutoSize = true, Location = new Point(20, y), ForeColor = Color.FromArgb(80, 80, 80) });
        y += 28;
        Controls.Add(new Label { Text = "Usuário ou e-mail", AutoSize = true, Location = new Point(20, y) });
        txUsuario.SetBounds(20, y + 20, 340, 26); txUsuario.Text = usuario; Controls.Add(txUsuario);
        y += 54;
        Controls.Add(new Label { Text = "Senha", AutoSize = true, Location = new Point(20, y) });
        txSenha.SetBounds(20, y + 20, 340, 26); txSenha.UseSystemPasswordChar = true; Controls.Add(txSenha);
        y += 58;
        btEntrar.Text = "Entrar"; btEntrar.SetBounds(20, y, 120, 32);
        btEntrar.BackColor = Icone.Azul; btEntrar.ForeColor = Color.White; btEntrar.FlatStyle = FlatStyle.Flat; btEntrar.FlatAppearance.BorderSize = 0;
        btEntrar.Click += delegate { Entrar(); };
        Controls.Add(btEntrar);
        LinkLabel esqueci = new LinkLabel { Text = "Esqueci minha senha", AutoSize = true, Location = new Point(160, y + 8) };
        esqueci.LinkClicked += delegate { try { Process.Start(txServidor.Text.Trim().TrimEnd('/') + "/apps/sgi.html"); } catch { } };
        Controls.Add(esqueci);
        y += 40;
        lbStatus.SetBounds(20, y, 340, 20); lbStatus.ForeColor = Color.FromArgb(185, 28, 28); Controls.Add(lbStatus);
        y += 22;
        Label lbServ = new Label { Text = "Servidor", AutoSize = true, Location = new Point(20, y + 4), ForeColor = Color.Gray, Font = new Font("Segoe UI", 8f) };
        Controls.Add(lbServ);
        txServidor.SetBounds(80, y, 280, 22); txServidor.Text = servidor; txServidor.Font = new Font("Segoe UI", 8f); txServidor.ForeColor = Color.Gray;
        Controls.Add(txServidor);

        AcceptButton = btEntrar;
        Shown += delegate { (txUsuario.Text == "" ? txUsuario : txSenha).Focus(); };
        // Quem abriu o app pode ter pedido janela oculta (o Windows aplica isso à
        // primeira janela mostrada). Mostra de novo, por garantia.
        HandleCreated += delegate
        {
            BeginInvoke((MethodInvoker)delegate { Icone.ShowWindow(Handle, 1); Icone.SetForegroundWindow(Handle); });
        };
    }

    void Entrar()
    {
        string usuario = txUsuario.Text.Trim(), senha = txSenha.Text, servidor = txServidor.Text.Trim().TrimEnd('/');
        if (usuario == "" || senha == "") { lbStatus.Text = "Preencha usuário e senha."; return; }
        if (!servidor.StartsWith("http://") && !servidor.StartsWith("https://")) { lbStatus.Text = "Servidor inválido."; return; }
        btEntrar.Enabled = false; lbStatus.ForeColor = Color.Gray; lbStatus.Text = "Entrando...";
        Dictionary<string, object> corpo = new Dictionary<string, object>();
        corpo["login"] = usuario; corpo["senha"] = senha; corpo["aparelho"] = Environment.MachineName;
        ThreadPool.QueueUserWorkItem(delegate
        {
            Dictionary<string, object> r = null; string erro = null;
            try { r = Api.Post(servidor, "app_entrar", null, corpo); }
            catch (Exception ex) { erro = ex.Message; }
            BeginInvoke((MethodInvoker)delegate
            {
                btEntrar.Enabled = true;
                if (erro != null) { lbStatus.ForeColor = Color.FromArgb(185, 28, 28); lbStatus.Text = erro; txSenha.SelectAll(); txSenha.Focus(); return; }
                object u; r.TryGetValue("user", out u);
                Dictionary<string, object> user = u as Dictionary<string, object>;
                if (Entrou != null) Entrou(servidor, usuario, Config.Txt(r, "chave", ""), Config.Txt(user, "name", usuario));
                Close();
            });
        });
    }
}

// ───────────── Ícone (desenhado aqui, sem arquivo) ─────────────
static class Icone
{
    public static readonly Color Azul = Color.FromArgb(27, 31, 59);
    static readonly Color Dourado = Color.FromArgb(176, 125, 34);
    static readonly Color Vermelho = Color.FromArgb(220, 38, 38);

    [DllImport("user32.dll")] public static extern bool DestroyIcon(IntPtr h);
    [DllImport("user32.dll")] public static extern bool ShowWindow(IntPtr h, int cmd);
    [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr h);

    public static Bitmap Desenhar(int t, int numero, bool vencida, bool apagado)
    {
        Bitmap b = new Bitmap(t, t, PixelFormat.Format32bppArgb);
        using (Graphics g = Graphics.FromImage(b))
        {
            g.SmoothingMode = SmoothingMode.AntiAlias;
            g.Clear(Color.Transparent);
            float s = t / 32f;
            using (GraphicsPath fundo = Arredondado(new RectangleF(1 * s, 1 * s, 30 * s, 30 * s), 7 * s))
            using (SolidBrush pb = new SolidBrush(apagado ? Color.FromArgb(120, 128, 140) : Azul))
                g.FillPath(pb, fundo);
            // sino
            using (GraphicsPath sino = new GraphicsPath())
            {
                sino.AddArc(9 * s, 6 * s, 14 * s, 14 * s, 180, 180);
                sino.AddLine(23 * s, 13 * s, 24 * s, 21 * s);
                sino.AddLine(24 * s, 21 * s, 26 * s, 23 * s);
                sino.AddLine(26 * s, 23 * s, 6 * s, 23 * s);
                sino.AddLine(6 * s, 23 * s, 8 * s, 21 * s);
                sino.AddLine(8 * s, 21 * s, 9 * s, 13 * s);
                sino.CloseFigure();
                using (SolidBrush br = new SolidBrush(Color.White)) g.FillPath(br, sino);
            }
            using (SolidBrush br = new SolidBrush(apagado ? Color.White : Dourado))
                g.FillEllipse(br, 13 * s, 23 * s, 6 * s, 5 * s);
            if (numero > 0)
            {
                string txt = numero > 9 ? "9+" : numero.ToString();
                float d = (numero > 9 ? 17 : 15) * s;
                RectangleF r = new RectangleF(t - d, 0, d, d);
                using (SolidBrush br = new SolidBrush(vencida ? Vermelho : Dourado)) g.FillEllipse(br, r);
                using (Font f = new Font("Segoe UI", (numero > 9 ? 7.5f : 9f) * s, FontStyle.Bold, GraphicsUnit.Pixel))
                using (StringFormat sf = new StringFormat { Alignment = StringAlignment.Center, LineAlignment = StringAlignment.Center })
                using (SolidBrush br = new SolidBrush(Color.White))
                {
                    g.TextRenderingHint = System.Drawing.Text.TextRenderingHint.AntiAliasGridFit;
                    g.DrawString(txt, f, br, new RectangleF(r.X, r.Y + 0.5f * s, r.Width, r.Height), sf);
                }
            }
        }
        return b;
    }

    static GraphicsPath Arredondado(RectangleF r, float raio)
    {
        GraphicsPath p = new GraphicsPath();
        float d = raio * 2;
        p.AddArc(r.X, r.Y, d, d, 180, 90);
        p.AddArc(r.Right - d, r.Y, d, d, 270, 90);
        p.AddArc(r.Right - d, r.Bottom - d, d, d, 0, 90);
        p.AddArc(r.X, r.Bottom - d, d, d, 90, 90);
        p.CloseFigure();
        return p;
    }

    // .ico com PNG dentro (16, 24, 32, 48, 64, 256), para o build.
    public static void SalvarIco(string arquivo)
    {
        int[] tams = { 16, 24, 32, 48, 64, 256 };
        List<byte[]> pngs = new List<byte[]>();
        foreach (int t in tams)
            using (Bitmap b = Desenhar(t, 0, false, false))
            using (MemoryStream ms = new MemoryStream()) { b.Save(ms, ImageFormat.Png); pngs.Add(ms.ToArray()); }
        using (BinaryWriter w = new BinaryWriter(File.Create(arquivo)))
        {
            w.Write((short)0); w.Write((short)1); w.Write((short)tams.Length);
            int pos = 6 + 16 * tams.Length;
            for (int i = 0; i < tams.Length; i++)
            {
                w.Write((byte)(tams[i] >= 256 ? 0 : tams[i])); w.Write((byte)(tams[i] >= 256 ? 0 : tams[i]));
                w.Write((byte)0); w.Write((byte)0); w.Write((short)1); w.Write((short)32);
                w.Write(pngs[i].Length); w.Write(pos);
                pos += pngs[i].Length;
            }
            foreach (byte[] p in pngs) w.Write(p);
        }
    }
}

// ───────────── Iniciar com o Windows e desinstalar ─────────────
static class Instalacao
{
    public static bool IniciaComWindows()
    {
        using (RegistryKey k = Registry.CurrentUser.OpenSubKey(Programa.ChaveRun))
            return k != null && k.GetValue(Programa.Nome) != null;
    }

    public static void DefinirIniciar(bool sim)
    {
        using (RegistryKey k = Registry.CurrentUser.CreateSubKey(Programa.ChaveRun))
        {
            if (sim) k.SetValue(Programa.Nome, "\"" + Application.ExecutablePath + "\"");
            else if (k.GetValue(Programa.Nome) != null) k.DeleteValue(Programa.Nome);
        }
    }

    public static int Desinstalar()
    {
        if (MessageBox.Show("Remover o SGI Redentor (app e avisos) deste computador?", "Desinstalar SGI Avisos",
            MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) return 1;
        // fecha a cópia que estiver aberta
        foreach (Process p in Process.GetProcessesByName(Path.GetFileNameWithoutExtension(Application.ExecutablePath)))
            if (p.Id != Process.GetCurrentProcess().Id) { try { p.Kill(); p.WaitForExit(5000); } catch { } }
        try { DefinirIniciar(false); } catch { }
        try { Registry.CurrentUser.DeleteSubKeyTree(Programa.ChaveDesinstalar, false); } catch { }
        try
        {
            foreach (string atalho in new string[] {
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), Programa.Nome + ".lnk"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), "SGI Redentor.lnk"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), "SGI Redentor.lnk") })
                if (File.Exists(atalho)) File.Delete(atalho);
        }
        catch { }
        try { Directory.Delete(Programa.Pasta, true); } catch { }
        MessageBox.Show("SGI Avisos removido.", "Desinstalar SGI Avisos", MessageBoxButtons.OK, MessageBoxIcon.Information);
        // apaga a pasta do programa logo depois que este processo fechar
        string pasta = Path.GetDirectoryName(Application.ExecutablePath);
        ProcessStartInfo psi = new ProcessStartInfo("cmd.exe", "/c ping 127.0.0.1 -n 3 > nul & rmdir /s /q \"" + pasta + "\"");
        psi.CreateNoWindow = true; psi.UseShellExecute = false; psi.WorkingDirectory = Path.GetTempPath();
        Process.Start(psi);
        return 0;
    }
}
