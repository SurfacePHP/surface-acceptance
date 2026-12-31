<?php
declare(strict_types=1);

use Surface\{AppInfo\AppInfo, Archive\Archive, AudioRecorder\AudioRecorder, Battery\Battery,
    Cache\Cache, Csv\Csv, Geo\Geo, Geocoding\Geocoding, ImageCropper\ImageCropper,
    InAppReview\InAppReview, PathProvider\Paths, Pdf\Pdf, Preferences\Preferences,
    Printing\Printing, QrGenerator\QrGenerator, Sensors\Sensors, Timezone\Timezone,
    UrlLauncher\UrlLauncher, WebSocket\WebSocket};

// Only prepared RC.6 projects receive this file and the matching SDK list.
function labCatalog(): array
{
    static $groups;
    if (isset($groups)) return $groups;
    $api = [];
    foreach (require __DIR__.'/portable.php' as $slug => $class) {
        if (!preg_match('/^[a-z]+(?:-[a-z]+)*$/D', $slug) || !class_exists($class)) {
            throw new RuntimeException("Нет пакета $slug");
        }
        $api[$slug] = [substr($class, strrpos($class, '\\') + 1),
            "Запусти tests/api.php из установленного пакета $slug. Проверяются результаты и обработка ошибок."];
    }
    if (count($api) !== 31) throw new RuntimeException('Неполный набор PHP');
    return $groups = [
        'Файлы и данные' => [
            'archive' => ['ZIP', 'Создать архив, извлечь данные, сравнить байты и удалить временные файлы.'],
            'cache' => ['Кеш', 'Записать двоичное значение, прочитать и удалить его.'],
            'preferences' => ['Настройки', 'Сохранить список строк, прочитать и удалить тестовый ключ.'],
            'csv' => ['CSV', 'Проверить кавычки, запятые, перенос строки и Юникод.'],
            'geo' => ['Маршрут', 'Сверить координаты после кодирования и декодирования.'],
            'pdf' => ['PDF', 'Сформировать две страницы в памяти и проверить структуру.'],
            'qr-generator' => ['Создание QR', 'Проверить размеры матрицы и SVG. Декодирование проверяется отдельно.'],
            'timezone' => ['Часовые пояса', 'Нью-Йорк: при переводе часов 01:30 встречается дважды.'],
            'websocket' => ['WebSocket', 'Проверить отказ для адреса с фрагментом. Без подключения.'],
            'url-launcher' => ['Ссылки', 'Проверить отказ для file://. Внешнее приложение не запускается.'],
        ],
        'Системные сервисы' => [
            'app-info' => ['Приложение', 'Сверь название и версию с данными приложения.'],
            'battery' => ['Батарея', 'Сверь заряд с показаниями ОС. При отсутствии батареи выбери «Пропуск».'],
            'path-provider' => ['Каталоги', 'Проверить три каталога и очистку временной папки в автономном приложении.'],
            'audio-recorder' => ['Диктофон', 'Только состояние записи и разрешения. Микрофон не включается.'],
            'sensors' => ['Датчики', 'Проверить наличие акселерометра и гироскопа.'],
            'geocoding' => ['Геокодирование', 'Только доступность сервиса. Адрес не отправляется.'],
            'image-cropper' => ['Обрезка PNG', 'Из изображения 2 × 1 извлечь правый пиксель. Ожидается зелёный PNG размером 1 × 1.'],
            'printing' => ['Печать', 'Проверить доступность печати без открытия диалога.'],
            'in-app-review' => ['Отзывы', 'Узнать провайдера. Запрос на оценку не отправляется.'],
        ],
        'PHP · проверки из пакетов' => $api,
    ];
}

function labCheck(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Результат отличается от ожидаемого');
}

function labZip(string $root): string
{
    $dir = Paths::scratch($root);
    $bytes = "Москва\0\xff";
    try {
        labCheck(file_put_contents("$dir/source", $bytes) === strlen($bytes));
        $zip = new Archive();
        $zip->create("$dir/test.zip", ['test.bin' => "$dir/source"]);
        $list = $zip->entries("$dir/test.zip");
        labCheck(count($list) === 1 && $list[0]['name'] === 'test.bin' && $list[0]['size'] === strlen($bytes));
        $zip->extract("$dir/test.zip", "$dir/out");
        labCheck(file_get_contents("$dir/out/test.bin") === $bytes);
    } finally {
        foreach (['out/test.bin', 'test.zip', 'source'] as $name) {
            if (is_file("$dir/$name")) labCheck(unlink("$dir/$name"));
        }
        if (is_dir("$dir/out")) labCheck(rmdir("$dir/out"));
        labCheck(rmdir($dir));
    }
    return 'ZIP: байты совпали, файлы удалены';
}

// Only the one-pixel test image: the first pixel has zero predictors for all five PNG filters.
function labGreenPixel(mixed $encoded): void
{
    labCheck(is_string($encoded) && strlen($encoded) < 8192);
    $png = base64_decode($encoded, true);
    labCheck(is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n"));
    $data = $palette = $alpha = '';
    for ($i = 8; $i + 12 <= strlen($png); $i += $size + 12) {
        $size = unpack('N', $png, $i)[1];
        labCheck($size <= strlen($png) - $i - 12);
        $type = substr($png, $i + 4, 4);
        $bytes = substr($png, $i + 8, $size);
        labCheck(substr($png, $i + 8 + $size, 4) === pack('N', crc32($type.$bytes)));
        if ($i === 8) {
            labCheck($type === 'IHDR' && $size === 13 && substr($bytes, 0, 8) === pack('NN', 1, 1)
                && substr($bytes, 10) === "\0\0\0");
            $depth = ord($bytes[8]);
            $color = ord($bytes[9]);
        } elseif ($type === 'IEND') {
            labCheck($size === 0 && $i + 12 === strlen($png) && $data !== '');
            $row = @gzuncompress($data, 6);
            labCheck(is_string($row) && strlen($row) >= 2 && ord($row[0]) <= 4);
            if ($color === 3) {
                labCheck(in_array($depth, [1, 2, 4, 8], true) && strlen($row) === 2);
                $index = ord($row[1]) >> (8 - $depth);
                labCheck(substr($palette, 3 * $index, 3) === "\0\xff\0" && ($alpha[$index] ?? "\xff") === "\xff");
            } else {
                labCheck($depth === 8 && (($color === 2 && substr($row, 1) === "\0\xff\0"
                    && $alpha !== pack('nnn', 0, 255, 0)) || ($color === 6 && substr($row, 1) === "\0\xff\0\xff")));
            }
            return;
        } elseif ($type === 'IDAT') {
            $data .= $bytes;
        } elseif ($type === 'PLTE') {
            $palette = $bytes;
        } elseif ($type === 'tRNS') {
            $alpha = $bytes;
        } else {
            labCheck((ord($type[0]) & 32) !== 0);
        }
    }
    labCheck(false);
}

function labCatalogProbe(string $id, string $root): Generator
{
    if (isset(labCatalog()['PHP · проверки из пакетов'][$id])) {
        labCheck((static fn() => require __DIR__."/vendor/surfacephp/$id/tests/api.php")() === true);
        return "$id: тесты PHP пройдены";
    }
    $app = 'dev.surfacephp.lab50.catalog';
    switch ($id) {
        case 'archive':
            return labZip($root);
        case 'preferences':
        case 'cache':
            $store = $id === 'cache' ? new Cache($app) : new Preferences($app, 'lab');
            $key = bin2hex(random_bytes(12));
            $value = $id === 'cache' ? "A\0\xff" : ['Москва', '東京'];
            $store->set($key, $value);
            try {
                labCheck($store->has($key) && $store->get($key) === $value);
            } finally {
                labCheck($store->remove($key) && !$store->has($key));
            }
            return 'Значение совпало, ключ удалён';
        case 'csv':
            $csv = new Csv();
            $rows = [['"A",B', "строка\n2"], ['東京', 'Москва']];
            labCheck(iterator_to_array($csv->rows($csv->encode($rows))) === $rows);
            return 'Обе строки совпали';
        case 'geo':
            $points = [[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]];
            labCheck(Geo::decode(Geo::encode($points)) === $points);
            return 'Совпали три точки';
        case 'pdf':
            $pdf = Pdf::text("One\fTwo");
            labCheck(str_starts_with($pdf, '%PDF-') && substr_count($pdf, '/Type /Page ') === 2
                && str_ends_with(trim($pdf), '%%EOF'));
            return 'Две страницы, '.strlen($pdf).' байт';
        case 'qr-generator':
            $matrix = QrGenerator::matrix('Lab');
            labCheck(count($matrix) === 21 && array_all($matrix, fn($row) => count($row) === 21)
                && str_contains(QrGenerator::svg('Lab'), 'viewBox="0 0 29 29"'));
            return 'Матрица 21 × 21, с полями 29 × 29';
        case 'timezone':
            $times = Timezone::instants('America/New_York', '2024-11-03 01:30:00');
            labCheck($times === [1730611800, 1730615400]);
            return 'Два момента с разницей в час';
        case 'websocket':
        case 'url-launcher':
            try {
                $id === 'websocket' ? WebSocket::connect('wss://127.0.0.1/#fragment') : UrlLauncher::web('file:///lab');
            } catch (InvalidArgumentException) {
                return 'Адрес отклонён до открытия';
            }
            throw new RuntimeException('Принят недопустимый адрес');
        case 'battery':
            $result = (array) (yield Battery::status());
            labCheck(is_int($result['percent'] ?? null) && $result['percent'] >= 0 && $result['percent'] <= 100
                && array_key_exists('charging', $result) && (is_bool($result['charging']) || $result['charging'] === null));
            return $result['percent'].'%';
        case 'path-provider':
            if (getenv('SURFACE_PREVIEW_HOST') === '1') return 'Пропусти: нужен автономный запуск';
            $paths = in_array(labPlatform(), ['android', 'ios'], true) ? (array) (yield Paths::mobile()) : Paths::desktop($app);
            $dirs = [];
            foreach (['data', 'cache', 'temporary'] as $key) {
                labCheck(is_dir($paths[$key]));
                $dirs[] = realpath($paths[$key]);
            }
            labCheck(count(array_unique($dirs)) === 3 && rmdir(Paths::scratch($paths['temporary'])));
            return 'Три разных каталога, временная папка удалена';
        case 'audio-recorder':
            $audio = (array) (yield AudioRecorder::status());
            labCheck(in_array($audio['state'] ?? null, ['idle', 'recording', 'paused'], true) && is_bool($audio['granted'] ?? null));
            return $audio['state'].' · разрешение: '.($audio['granted'] ? 'есть' : 'нет');
        case 'sensors':
            $sensors = (array) (yield Sensors::available());
            labCheck(is_bool($sensors['accelerometer'] ?? null) && is_bool($sensors['gyroscope'] ?? null));
            return 'Акселерометр: '.($sensors['accelerometer'] ? 'есть' : 'нет').', гироскоп: '.($sensors['gyroscope'] ? 'есть' : 'нет');
        case 'geocoding':
        case 'printing':
            $available = yield ($id === 'printing' ? Printing::available() : Geocoding::available());
            labCheck(is_bool($available));
            return $available ? 'Сервис доступен' : 'Сервис недоступен';
        case 'in-app-review':
            $backend = yield InAppReview::backend();
            labCheck(in_array($backend, ['google-play', 'storekit'], true));
            return 'Провайдер: '.$backend;
        case 'image-cropper':
            $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAAD0lEQVR4nGP4z8DA8J8BAAf/Af8Bf4mnAAAAAElFTkSuQmCC', true);
            labGreenPixel(yield ImageCropper::crop($data, 1, 0, 1, 1));
            return 'PNG: зелёный пиксель 1 × 1';
        default:
            throw new InvalidArgumentException('Неизвестная проверка');
    }
}
