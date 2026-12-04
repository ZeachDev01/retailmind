param([Parameter(Mandatory = $true)][string]$Path, [switch]$AllowServiceRead)

$ErrorActionPreference = 'Stop'
if (-not [IO.File]::Exists($Path)) {
    [IO.File]::WriteAllText($Path, '')
}

$acl = [IO.File]::GetAccessControl($Path)
$acl.SetAccessRuleProtection($true, $false)
foreach ($rule in $acl.GetAccessRules($true, $false, [Security.Principal.SecurityIdentifier])) {
    $acl.RemoveAccessRuleSpecific($rule)
}
$currentSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$ownerSid = $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
foreach ($sid in @('S-1-5-18', 'S-1-5-32-544', $currentSid, $ownerSid)) {
    $identity = [Security.Principal.SecurityIdentifier]::new($sid)
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($identity, 'FullControl', 'Allow'))
}
if ($AllowServiceRead) {
    $serviceIdentity = [Security.Principal.SecurityIdentifier]::new('S-1-5-19')
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($serviceIdentity, 'Read', 'Allow'))
}
[IO.File]::SetAccessControl($Path, $acl)
