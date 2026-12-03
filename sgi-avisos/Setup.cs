// Instalador do SGI Avisos: copia o programa embutido para a pasta do usuário
// (%LOCALAPPDATA%\Programs\SGI Avisos), sem pedir administrador. Cria o atalho no
// menu Iniciar, liga "iniciar com o Windows", registra em "Aplicativos instalados"
// (para desinstalar) e abre o app. Com /s instala sem perguntar.
using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("Instalar SGI Redentor")]
[assembly: AssemblyProduct("SGI Avisos")]
[assembly: AssemblyCompany("AV Redentor")]
[assembly: AssemblyVersion("1.1.0.0")]
[assembly: AssemblyFileVersion("1.1.0.0")]

class Setup
{
    const string Nome = "SGI Avisos";
    const string Titulo = "Instalar SGI Redentor";

    [STAThread]
    static int Main(string[] args)
    {
        bool silencioso = false; string servidor = null;
        foreach (string a in args)
        {
            if (a == "/s" || a == "--silencioso") silencioso = true;
            if (a.StartsWith("--servidor=")) servidor = a.Substring(11);
        }
        string versao = Assembly.GetExecutingAssembly().GetName().Version.ToString(3);
        if (!silencioso && MessageBox.Show(
                "Instalar o SGI Redentor " + versao + " neste computador?\n\n" +
                "Cria o atalho SGI Redentor na área de trabalho, que abre o sistema numa janela própria, " +
                "e liga os avisos perto do relógio do Windows (documentos, reuniões e registros). " +
                "Você entra com o mesmo usuário e senha do SGI.",
                Titulo, MessageBoxButtons.OKCancel, MessageBoxIcon.Information) != DialogResult.OK)
            return 1;
        try
        {
            string pasta = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), @"Programs\" + Nome);
            string exe = Path.Combine(pasta, Nome + ".exe");
            Directory.CreateDirectory(pasta);

            // fecha a versão anterior, se estiver aberta
            foreach (Process p in Process.GetProcessesByName(Nome))
                try { p.Kill(); p.WaitForExit(5000); } catch { }

            using (Stream s = Assembly.GetExecutingAssembly().GetManifestResourceStream("SgiAvisos.exe"))
            using (FileStream f = File.Create(exe))
                s.CopyTo(f);

            string icone = Path.Combine(pasta, "sgi.ico");
            using (Stream s = Assembly.GetExecutingAssembly().GetManifestResourceStream("sgi.ico"))
            using (FileStream f = File.Create(icone))
                s.CopyTo(f);

            // "SGI Redentor" no menu Iniciar e na área de trabalho: abre o sistema
            // inteiro numa janela própria (e liga os avisos, se estiverem fechados).
            string antigo = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), Nome + ".lnk");
            if (File.Exists(antigo)) File.Delete(antigo);
            foreach (Environment.SpecialFolder lugar in new Environment.SpecialFolder[] { Environment.SpecialFolder.Programs, Environment.SpecialFolder.DesktopDirectory })
                Atalho(Path.Combine(Environment.GetFolderPath(lugar), "SGI Redentor.lnk"), exe, "--abrir", pasta, icone);

            using (RegistryKey k = Registry.CurrentUser.CreateSubKey(@"Software\Microsoft\Windows\CurrentVersion\Run"))
                k.SetValue(Nome, "\"" + exe + "\"");

            using (RegistryKey k = Registry.CurrentUser.CreateSubKey(@"Software\Microsoft\Windows\CurrentVersion\Uninstall\SGIAvisos"))
            {
                k.SetValue("DisplayName", "SGI Redentor (app e avisos)");
                k.SetValue("DisplayVersion", versao);
                k.SetValue("Publisher", "AV Redentor");
                k.SetValue("DisplayIcon", icone);
                k.SetValue("InstallLocation", pasta);
                k.SetValue("UninstallString", "\"" + exe + "\" --desinstalar");
                k.SetValue("NoModify", 1, RegistryValueKind.DWord);
                k.SetValue("NoRepair", 1, RegistryValueKind.DWord);
                k.SetValue("EstimatedSize", (int)(new FileInfo(exe).Length / 1024), RegistryValueKind.DWord);
            }

            ProcessStartInfo psi = new ProcessStartInfo(exe, servidor != null ? "\"--servidor=" + servidor + "\"" : "");
            psi.WorkingDirectory = pasta;
            psi.WindowStyle = ProcessWindowStyle.Normal;
            Process.Start(psi);
            return 0;
        }
        catch (Exception ex)
        {
            if (!silencioso)
                MessageBox.Show("Não deu para instalar: " + ex.Message, Titulo, MessageBoxButtons.OK, MessageBoxIcon.Error);
            return 2;
        }
    }

    // Atalho .lnk pelo WScript.Shell, sem referência extra.
    static void Atalho(string arquivo, string alvo, string args, string pasta, string icone)
    {
        Type tipo = Type.GetTypeFromProgID("WScript.Shell");
        object shell = Activator.CreateInstance(tipo);
        object lnk = tipo.InvokeMember("CreateShortcut", BindingFlags.InvokeMethod, null, shell, new object[] { arquivo });
        Type tl = lnk.GetType();
        tl.InvokeMember("TargetPath", BindingFlags.SetProperty, null, lnk, new object[] { alvo });
        tl.InvokeMember("Arguments", BindingFlags.SetProperty, null, lnk, new object[] { args });
        tl.InvokeMember("WorkingDirectory", BindingFlags.SetProperty, null, lnk, new object[] { pasta });
        tl.InvokeMember("IconLocation", BindingFlags.SetProperty, null, lnk, new object[] { icone + ",0" });
        tl.InvokeMember("Description", BindingFlags.SetProperty, null, lnk, new object[] { "SGI Redentor" });
        tl.InvokeMember("Save", BindingFlags.InvokeMethod, null, lnk, null);
    }
}
