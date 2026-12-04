function Get-TunnelServiceBinDirectory {
    Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'RetailMind Tunnel'
}

function Get-TunnelServiceExecutable([string]$CommandLine) {
    if ($CommandLine -match '^\s*"([^"]+)"') { return $Matches[1] }
    if ($CommandLine -match '^\s*(\S+\.exe)(?:\s|$)') { return $Matches[1] }
}

function Test-RetailMindTunnelService([string]$CommandLine, [string]$BinaryName, [string]$LegacyDir, [string]$RunDir) {
    $executable = Get-TunnelServiceExecutable $CommandLine
    if ($executable -eq (Join-Path $LegacyDir $BinaryName)) { return $true }
    return $executable -eq (Join-Path (Get-TunnelServiceBinDirectory) $BinaryName) -and
        $CommandLine.IndexOf($RunDir + '\', [StringComparison]::OrdinalIgnoreCase) -ge 0
}

function Protect-TunnelServiceBinDirectory([string]$Path) {
    $item = Get-Item -LiteralPath $Path
    if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'The tunnel binary directory must not be a link.' }
    $acl = New-Object Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true, $false)
    $administrators = New-Object Security.Principal.SecurityIdentifier('S-1-5-32-544')
    $acl.SetOwner($administrators)
    foreach ($sid in @('S-1-5-32-544', 'S-1-5-18', 'S-1-5-19', 'S-1-5-32-545')) {
        $identity = New-Object Security.Principal.SecurityIdentifier($sid)
        $rights = if ($sid -in @('S-1-5-32-544', 'S-1-5-18')) { 'FullControl' } else { 'ReadAndExecute' }
        $rule = [Security.AccessControl.FileSystemAccessRule]::new($identity, $rights,
            'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $Path -AclObject $acl
}
