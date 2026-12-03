# Sends a file of raw printer bytes (ESC/POS) to a Windows printer queue, bypassing the driver's page rendering.
param([Parameter(Mandatory)][string]$Printer, [Parameter(Mandatory)][string]$Path)
$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public class RawPrinter {
  [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
  public class DOCINFO { [MarshalAs(UnmanagedType.LPWStr)] public string Name; [MarshalAs(UnmanagedType.LPWStr)] public string Output; [MarshalAs(UnmanagedType.LPWStr)] public string DataType; }
  [DllImport("winspool.drv", SetLastError = true, CharSet = CharSet.Unicode)] public static extern bool OpenPrinter(string n, out IntPtr h, IntPtr d);
  [DllImport("winspool.drv", SetLastError = true)] public static extern bool ClosePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true, CharSet = CharSet.Unicode)] public static extern bool StartDocPrinter(IntPtr h, int level, [In] DOCINFO di);
  [DllImport("winspool.drv", SetLastError = true)] public static extern bool EndDocPrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] public static extern bool StartPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] public static extern bool EndPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] public static extern bool WritePrinter(IntPtr h, byte[] b, int c, out int w);
  public static string Send(string printer, byte[] bytes) {
    IntPtr h;
    if (!OpenPrinter(printer, out h, IntPtr.Zero)) return "Cannot open printer '" + printer + "' (error " + Marshal.GetLastWin32Error() + ").";
    try {
      var di = new DOCINFO { Name = "MensaOS POS", DataType = "RAW" };
      if (!StartDocPrinter(h, 1, di)) return "The printer refused the job (error " + Marshal.GetLastWin32Error() + ").";
      try {
        StartPagePrinter(h); int w;
        bool ok = WritePrinter(h, bytes, bytes.Length, out w);
        EndPagePrinter(h);
        if (!ok || w != bytes.Length) return "Only " + w + " of " + bytes.Length + " bytes were written.";
      } finally { EndDocPrinter(h); }
    } finally { ClosePrinter(h); }
    return "";
  }
}
"@
$err = [RawPrinter]::Send($Printer, [System.IO.File]::ReadAllBytes($Path))
if ($err -ne '') { [Console]::Error.WriteLine($err); exit 1 }
