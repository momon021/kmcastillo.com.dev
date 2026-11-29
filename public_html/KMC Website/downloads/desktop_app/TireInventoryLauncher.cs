using System;
using System.Diagnostics;
using System.IO;
using System.Windows.Forms;

namespace KMCastillo.TireInventory
{
    public class Program
    {
        [STAThread]
        public static void Main(string[] args)
        {
            // Production URL on Hostinger
            string targetUrl = "https://kmcastillo.com/Inventory%20System/Tire_Inventory/login.php";

            // If a local config file exists, allow pointing to a local or staging server
            string configFile = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "app_config.txt");
            if (File.Exists(configFile))
            {
                try
                {
                    string custom = File.ReadAllText(configFile).Trim();
                    if (!string.IsNullOrEmpty(custom) && custom.StartsWith("http"))
                    {
                        targetUrl = custom;
                    }
                }
                catch { }
            }

            // Attempt to launch using Edge in Dedicated App Mode (No address bar, no tabs, standalone window)
            bool launched = false;

            string[] candidateBrowsers = new string[]
            {
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86), @"Microsoft\Edge\Application\msedge.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), @"Microsoft\Edge\Application\msedge.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86), @"Google\Chrome\Application\chrome.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), @"Google\Chrome\Application\chrome.exe"),
                "msedge.exe",
                "chrome.exe"
            };

            foreach (string browser in candidateBrowsers)
            {
                try
                {
                    if (File.Exists(browser) || !browser.Contains(@"\"))
                    {
                        ProcessStartInfo psi = new ProcessStartInfo();
                        psi.FileName = browser;
                        psi.Arguments = string.Format("--app=\"{0}\" --window-size=1366,820", targetUrl);
                        psi.UseShellExecute = true;
                        Process.Start(psi);
                        launched = true;
                        break;
                    }
                }
                catch
                {
                    // Continue to next candidate
                }
            }

            // Fallback: If neither Edge nor Chrome found with --app flag, launch system default browser
            if (!launched)
            {
                try
                {
                    Process.Start(new ProcessStartInfo(targetUrl) { UseShellExecute = true });
                }
                catch (Exception ex)
                {
                    MessageBox.Show("Unable to launch Tire Inventory: " + ex.Message, "KM Castillo Tire Inventory", MessageBoxButtons.OK, MessageBoxIcon.Error);
                }
            }
        }
    }
}
