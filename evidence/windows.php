<?php
declare(strict_types=1);

function u32(string $s, int $i): int
{
    return unpack('V', $s, $i)[1];
}

function metadata(string $s): array
{
    $pe = u32($s, 60);
    if (substr($s, $pe, 4) !== "PE\0\0" || unpack('v', $s, $pe + 24)[1] !== 0x20b) {
        throw new RuntimeException('Expected PE32+');
    }
    $dirs = $pe + 24 + 112;
    $sections = $pe + 24 + unpack('v', $s, $pe + 20)[1];
    $offset = static function (int $rva) use ($s, $pe, $sections): int {
        $count = unpack('v', $s, $pe + 6)[1];
        for ($i = 0; $i < $count; ++$i) {
            $row = $sections + 40 * $i;
            $delta = $rva - u32($s, $row + 12);
            if ($delta >= 0 && $delta < u32($s, $row + 16)) return u32($s, $row + 20) + $delta;
        }
        throw new RuntimeException('Unexpected PE directory');
    };
    $fields = ['COFF timestamp' => [$pe + 8, 4], 'checksum' => [$pe + 24 + 64, 4]];
    if (u32($s, $dirs)) $fields['export timestamp'] = [$offset(u32($s, $dirs)) + 4, 4];
    $debug = $dirs + 6 * 8;
    if (u32($s, $debug)) {
        $start = $offset(u32($s, $debug));
        for ($n = 0; $n + 28 <= u32($s, $debug + 4); $n += 28) {
            $row = $start + $n;
            $fields["debug timestamp $n"] = [$row + 4, 4];
            $ptr = u32($s, $row + 24);
            if (u32($s, $row + 12) === 2 && substr($s, $ptr, 4) === 'RSDS') {
                $fields["PDB GUID $n"] = [$ptr + 4, 16];
            }
        }
    }
    return $fields;
}

$files = glob('first/native/windows/x64/*.dll');
if (count($files) !== 11 || count(glob('second/native/windows/x64/*.dll')) !== 11) exit(1);
$unknown = 0;
foreach ($files as $path) {
    $a = file_get_contents($path);
    $b = file_get_contents('second/' . substr($path, 6));
    $fields = metadata($a);
    if (strlen($a) !== strlen($b) || $fields !== metadata($b)) throw new RuntimeException("Layout changed: $path");
    $changed = [];
    $unmapped = [];
    for ($i = 0; $i < strlen($a); ++$i) {
        if ($a[$i] === $b[$i]) continue;
        foreach ($fields as $name => [$start, $length]) {
            if ($i >= $start && $i < $start + $length) {
                $changed[$name] = ($changed[$name] ?? 0) + 1;
                continue 2;
            }
        }
        if (count($unmapped) < 15) $unmapped[] = $i;
        ++$unknown;
    }
    echo basename($path), ' ', json_encode(compact('changed', 'unmapped')), "\n";
}
echo "Differing bytes outside named metadata: $unknown\n";
exit((int) ($unknown !== 0));
