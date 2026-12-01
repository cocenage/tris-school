# Enable native Android capture protection in the generated DEV activity.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$main = Join-Path $root 'app\src\main\java\eu\trisservice\academy\dev\MainActivity.java'
$gradle = Join-Path $root 'app\build.gradle'
if (!(Test-Path $main) -or !(Test-Path $gradle)) { throw 'Expected DEV Android activity not found.' }
if ([IO.File]::ReadAllText($gradle) -notmatch 'applicationId\s+["'']eu\.trisservice\.academy\.dev["'']') {
    throw 'Refusing to patch a non-DEV Android package.'
}
$old = [IO.File]::ReadAllText($main)
$flag = 'getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);'
if ($old.Contains($flag)) { return }
if ($old.Contains('TRIS DEV NATIVE TELEGRAM BRIDGE')) {
    if (!$old.Contains('super.onCreate(savedInstanceState);')) { throw 'Unexpected Telegram activity structure.' }
    $new = $old.Replace('super.onCreate(savedInstanceState);', $flag + [Environment]::NewLine + '        super.onCreate(savedInstanceState);')
} elseif ($old -match '(?s)^\s*package\s+eu\.trisservice\.academy\.dev\s*;\s*import\s+com\.getcapacitor\.BridgeActivity\s*;\s*public\s+class\s+MainActivity\s+extends\s+BridgeActivity\s*\{\s*\}\s*$') {
    $new = @'
/* TRIS DEV SECURE ACTIVITY */
package eu.trisservice.academy.dev;

import android.os.Bundle;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);
        super.onCreate(savedInstanceState);
    }
}
'@
} else {
    throw 'MainActivity is customized. Add FLAG_SECURE in onCreate without replacing existing code.'
}
[IO.File]::WriteAllText($main, $new, (New-Object System.Text.UTF8Encoding($false)))
Write-Host 'Native screen capture protection enabled for TRIS DEV.'
