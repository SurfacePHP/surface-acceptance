<?php

declare(strict_types=1);

require (getenv('SURFACE_TESTS') ?: getcwd() . '/tests') . '/display.php';
[, $bundle, $artifacts] = $argv;
$executable = realpath($bundle . '/surface');
ensure($executable && is_executable($executable), 'Expected a standalone Lab build');
$ui = new TestDisplay($artifacts);
$ui->env['HOME'] = $ui->dir;
$ui->env['SURFACE_DATA_DIR'] = $ui->dir . '/data/app';
$ui->env['XDG_CONFIG_HOME'] = $ui->dir . '/config';
unset($ui->env['SURFACE_PLUGIN_CACHE'], $ui->env['SURFACE_SOURCE_ROOT'], $ui->env['LAB_OS']);
$find = static function (string $name, string $needle, bool $press = false) use ($ui): void {
    $rows = until(static function () use ($ui, $name, $needle) {
        $path = $ui->shot($name);
        $target = $ui->dir . '/enlarged.png';
        run(['magick', $path, '-resize', '250%', '-colorspace', 'Gray', $target]);
        foreach ([11, 6] as $psm) {
            $rows = words($target, $psm, 'rus+eng');
            if (mb_stripos(textOf($rows), $needle) !== false) {
                return $rows;
            }
        }
        return null;
    }, $needle, 16);
    if ($press) {
        $row = array_find($rows, static fn($r) => mb_stripos($r['text'], $needle) !== false);
        ensure($row !== null, 'Expected a visible control');
        $ui->command('click', (int) ($row['x'] / 2.5), (int) ($row['y'] / 2.5));
    }
    echo $name . ' ' . $needle . "\n";
};
$ui->start([$executable], 'Surface Lab', 'lab', [440, 730]);
$footer = static function (string $name, string $label, bool $first) use ($ui): void {
    $target = $ui->dir . '/footer.png';
    $x = $first ? 26 : 30;
    $width = $first ? 108 : 380;
    until(static function () use ($ui, $name, $target, $label, $x, $width) {
        $path = $ui->shot($name);
        run(['magick', $path, '-crop', "{$width}x37+{$x}+676", '+repage', '-resize', '400%',
            '-colorspace', 'Gray', '-negate', $target]);
        return mb_stripos(textOf(words($target, 7, 'rus')), $label) !== false;
    }, "Missing $label");
    $ui->command('click', $x + intdiv($width, 2), 693);
};
$find('linux', 'Linux');
$find('home', 'Начать', true);
$find('sqlite', 'Запустить', true);
$find('matched', 'совпала и удалена');
$footer('grade', 'Прошло', true);
$find('sync', 'Запустить', true);
$find('ack', 'подтверждена и очищена');
$footer('grade-sync', 'Прошло', true);
$find('third', 'фото');
$ui->close();
$ui->start([$executable], 'Surface Lab', 'restart', [440, 730]);
$find('restored', 'Продолжить');
$footer('report', 'Результаты', false);
$find('file', 'Файл отчёта');
$ui->close();
$paths = glob($ui->dir . '/data/*/lab/linux.json');
ensure(count($paths) === 1, 'Expected a single local Lab report');
$data = json_decode(file_get_contents($paths[0]), true, flags: JSON_THROW_ON_ERROR);
ensure(array_keys($data) === ['sqlite', 'sync'] && array_column($data, 'result') === ['pass', 'pass'],
    'Wrong results after restart');
foreach ($data as $record) {
    ensure(array_keys($record) === ['test', 'result', 'time'], 'Unexpected persisted fields');
}
copy($paths[0], $ui->artifacts . '/report.json');
echo "SQLite, offline sync, private report and restart passed on Linux\n";
