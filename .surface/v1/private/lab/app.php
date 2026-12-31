<?php
declare(strict_types=1);

require_once getenv('SURFACE_AUTOLOAD');
require_once __DIR__.'/vendor/autoload.php';
require_once __DIR__.'/extended.php';
require_once __DIR__.'/automatic.php';
if (is_file(__DIR__.'/catalog.php')) require_once __DIR__.'/catalog.php';

use Surface\{App, Button, Column, Native, Nsh, Row, Signal, Text};
use Surface\{BackgroundTasks\BackgroundTasks, Biometrics\Biometrics, Ble\Ble, Calendar\Calendar,
    Camera\Camera, Charts\Charts, Clipboard\Clipboard, Contacts\Contacts, Editor\Editor,
    EmojiPicker\EmojiPicker, Files\Files, ForceUpdate\ForceUpdate, Haptics\Haptics, Location\Location,
    Math\Math, NativeMaps\NativeMaps, Network\Network, Nfc\Nfc, Notifications\Notifications,
    Permissions\Permissions, Photos\Photos, Push\Push, QrScanner\QrScanner, RichEditor\RichEditor,
    Screenshots\Screenshots, SecureStorage\SecureStorage, Share\Share, Shortcuts\Shortcuts,
    Speech\Speech, SyntaxHighlight\SyntaxHighlight, Terminal\Terminal, TextToSpeech\TextToSpeech};

const GROUPS = [
    'Телефон' => [
        'device'=>['Устройство','Сверь платформу и архитектуру клиента.'],
        'network'=>['Сеть','Сверь тип подключения с настройками устройства.'],
        'permissions'=>['Разрешения','Запрос доступа к камере. Проверь ответ после выбора.'],
        'bio'=>['Биометрия','На симуляторе включи Features → Face ID → Enrolled, затем Matching Face.'],
        'haptics'=>['Вибрация','Проверь короткий импульс на телефоне. В симуляторе пропусти.'],
        'version'=>['Версия','Сравни номер сборки Surface Go с минимальным значением 2.'],
    ],
    'Медиа' => [
        'camera'=>['Камера','Сделай тестовый снимок. Камеры в iOS Simulator нет.'],
        'qr'=>['Сканер QR','Наведи камеру на тестовый код без личных данных.'],
        'photos'=>['Галерея','Выбери одну тестовую картинку. Копия передаётся на ПК.'],
        'screens'=>['Скриншот','Снимок остаётся в кэше Surface Go. Нажми «Показать снимок», чтобы посмотреть его через меню отправки.'],
        'tts'=>['Синтез речи','Проверь громкость. Должно прозвучать «Проверка звука».'],
        'speech'=>['Диктовка','Скажи короткую фразу после запроса доступа. Текст не записывается в отчёт.'],
    ],
    'Данные' => [
        'files'=>['Файлы','Выбери небольшой тестовый TXT. Содержимое передаётся на ПК.'],
        'clipboard'=>['Буфер обмена','Заменит содержимое буфера строкой Surface Lab и проверит чтение.'],
        'secure'=>['Защищённое хранилище','Создать случайное значение, прочитать и удалить тестовый ключ.'],
        'contacts'=>['Контакты','Выбери тестовый контакт с телефоном. Данные передаются на ПК.'],
        'calendar'=>['Календарь','Открой редактор тестового события. Сохранение необязательно.'],
        'share'=>['Поделиться','Проверь системное меню отправки. Можно закрыть без отправки.'],
    ],
    'Система' => [
        'notify'=>['Уведомления','Разреши уведомления и проверь шторку или центр уведомлений.'],
        'push'=>['Push','Проверяется только наличие провайдера, без подписки и доставки.'],
        'jobs'=>['Фоновые задачи','Поставь задачу, сверни клиент и вернись через минуту. ОС выбирает время. Проверка заберёт все завершённые ID Surface Go.'],
        'shortcuts'=>['Ярлыки','Добавь пункт Lab в меню иконки, проверь долгим нажатием и удали его.'],
        'location'=>['Геопозиция','В Simulator укажи Features → Location. Координаты передаются на ПК.'],
        'maps'=>['Карты','Открой карту Парижа и проверь масштабирование.'],
    ],
    'Связь' => [
        'ble'=>['Bluetooth LE','Включи Bluetooth и поднеси BLE-устройство. Поиск займёт 5 секунд.'],
        'nfc'=>['Метка NFC','Нажми «Запустить». Если Android предложит включить NFC, включи его и вернись. Поднеси тестовую метку. Записи на неё не будет.'],
    ],
    'Интерфейс' => [
        'charts'=>['График','Проверь пять столбцов. Четвёртый должен быть самым высоким.'],
        'math'=>['Формула','Проверь отображение дроби и верхнего индекса.'],
        'syntax'=>['Подсветка кода','Проверь цветовое выделение PHP-кода.'],
        'emoji'=>['Эмодзи','Нажми любой эмодзи и проверь получение события.'],
        'editor'=>['Редактор кода','Измени текст и нажми «Прочитать». Используй только тестовые данные.'],
        'rich'=>['Форматированный текст','Вставь тестовую фразу и попробуй редактировать её.'],
        'terminal'=>['Терминал','Выведи цветную строку. Команды не исполняются.'],
    ],
];
const MARKS = ['pass'=>'Прошло','fail'=>'Ошибка','skip'=>'Пропуск'];
const OS = ['android'=>'Android','ios'=>'iOS','linux'=>'Linux','macos'=>'macOS','windows'=>'Windows'];

// Pairing data and local service settings must never be exported with the application.
function labData(): string {
    static $path;
    if (isset($path)) return $path;
    $preview=getenv('SURFACE_PREVIEW_HOST')==='1';
    $root=$preview?__DIR__.'/.surface':(new Surface\Storage('dev.surfacephp.lab50'))->directory();
    if (is_link($root) || is_link($root.'/lab')) throw new RuntimeException('Нужен локальный каталог отчётов');
    if (!is_dir($root.'/lab') && !mkdir($root.'/lab',0700,true)) throw new RuntimeException('Не удалось создать каталог отчётов');
    return $path=$root.'/lab';
}
function labPlatform(): string {
    if (getenv('SURFACE_PREVIEW_HOST')==='1') return getenv('LAB_OS')==='ios'?'ios':'android';
    if (function_exists('surface_native_call')) {
        $device=Surface\Device\Device::info();
        if (isset(OS[$device['platform']])) return $device['platform'];
    }
    return match(PHP_OS_FAMILY){'Windows'=>'windows','Darwin'=>'macos',default=>'linux'};
}
const VISUAL = ['charts','math','syntax','editor','emoji','rich','terminal'];
const JOB = 734192;

function labGroups(): array {
    $groups=EXTRA_GROUPS+GROUPS;
    return function_exists('labCatalog') ? $groups+labCatalog() : $groups;
}

function actions(string $id): array {
    if (isset(array_merge(...array_values(EXTRA_GROUPS))[$id])) return extraActions($id);
    return match($id) {
        'charts','math','syntax','emoji'=>[],
        'screens'=>['run'=>'Сделать снимок','show'=>'Показать снимок'],
        'jobs'=>['run'=>'Назначить','drain'=>'Проверить','cancel'=>'Отмена'],
        'shortcuts'=>['run'=>'Добавить','ids'=>'Список','remove'=>'Удалить'],
        'bio','camera','ble','nfc','speech'=>['check'=>'Доступность','run'=>'Запустить'],
        'editor'=>['run'=>'Прочитать'],
        'rich'=>['run'=>'Вставить текст'],
        'terminal'=>['run'=>'Вывести строку'],
        default=>['run'=>'Запустить проверку'],
    };
}

function probe(string $id, string $op, bool $ios): Generator {
    static $capture=null;
    $check = $op==='check';
    $available = fn($ok)=>$ok ? 'Доступно' : 'Недоступно на этом устройстве';
    switch ($id) {
        case 'device':
            $v = (array)(yield Native::request('device','info'));
            return ($v['platform']??'?').' · '.($v['architecture']??'?');
        case 'network':
            $v = (array)(yield Network::status());
            return ($v['connected']?'Подключено':'Нет сети').' · '.implode(', ', $v['transports']??[]);
        case 'permissions':
            $v = (array)(yield Permissions::request($ios?'camera':'android.permission.CAMERA'));
            return $v['granted']?'Доступ разрешён':'В доступе отказано';
        case 'bio':
            if ($check) return $available(yield Biometrics::isAvailable());
            return (yield Biometrics::authenticate('Surface Lab'))?'Подтверждено':'Отмена';
        case 'haptics': return (yield Haptics::vibrate(350))?'Импульс отправлен':'Нет вибромотора';
        case 'version':
            $v=(array)(yield ForceUpdate::check(2));
            return 'Сборка '.$v['installed'].($v['required']?' · нужно обновление':' · подходит');
        case 'camera':
            if ($check) return $available(yield Camera::isAvailable());
            return (yield Camera::capture())?'Снимок получен':'Отмена';
        case 'qr':
            $v=yield QrScanner::scan();
            return $v?'Код прочитан · '.strlen($v).' байт':'Отмена';
        case 'screens':
            if ($op==='show') {
                if (!$capture) return 'Сначала сделай снимок';
                yield Share::files([$capture]);
                return 'Проверь изображение в меню отправки';
            }
            $capture=yield Screenshots::capture();
            return $capture?'PNG в кэше. Нажми «Показать снимок».':'Снимка нет';
        case 'tts': return (yield TextToSpeech::speak('Проверка звука','ru-RU'))===false?'Голос недоступен':'Проверь звук';
        case 'files':
            $v=yield Files::pick('text/plain');
            return $v?'Получен файл':'Отмена';
        case 'clipboard':
            yield Clipboard::writeText('Surface Lab');
            return (yield Clipboard::readText())==='Surface Lab'?'Текст совпал':'Текст не совпал';
        case 'secure':
            $key='surfaceLab'.bin2hex(random_bytes(5));
            $value=bin2hex(random_bytes(12));
            yield SecureStorage::set($key,$value);
            $read=yield SecureStorage::get($key);
            yield SecureStorage::delete($key);
            $after=yield SecureStorage::get($key);
            return $read===$value && $after===null?'Запись, чтение и удаление подтверждены':'Значения не совпали';
        case 'contacts': return (yield Contacts::pick())?'Контакт получен':'Отмена';
        case 'calendar':
            $start=time()+3600;
            $v=yield Calendar::add('Surface Lab',$start,$start+900);
            return $v?'Запрос передан календарю':'Отмена';
        case 'share': yield Share::text('Surface Lab'); return 'Проверь меню отправки';
        case 'notify':
            $v=(array)(yield Permissions::request($ios?'notifications':'android.permission.POST_NOTIFICATIONS'));
            if (!$v['granted']) return 'Уведомления запрещены';
            yield Notifications::show('Surface Lab','Тестовое уведомление');
            return 'Проверь уведомления';
        case 'jobs':
            if ($op==='drain') return in_array(JOB,yield BackgroundTasks::drain(),true)?'Задача завершена':'Выполнение пока не подтверждено';
            if ($op==='cancel') { yield BackgroundTasks::cancel(JOB); return 'Отмена запрошена'; }
            return (yield BackgroundTasks::schedule(JOB,15))?'Назначено · сверни приложение':'Планирование недоступно';
        case 'shortcuts':
            if ($op==='ids') return in_array('lab_probe',yield Shortcuts::ids(),true)?'Lab найден в меню':'Lab отсутствует';
            if ($op==='remove') { yield Shortcuts::remove('lab_probe'); return 'Удаление запрошено'; }
            return (yield Shortcuts::set('lab_probe','Lab'))?'Проверь меню иконки':'Не добавлено';
        case 'location':
            if ($op==='enable') return (yield Native::request('location','requestEnable'))?'Местоположение включено. Повтори проверку.':'Местоположение выключено.';
            $v=yield Location::current();
            return $v?'Точность: '.round(((array)$v)['accuracy']??0).' м':'Нет координат';
        case 'maps': yield NativeMaps::open(48.85837,2.29448,'Tour Eiffel'); return 'Проверь карту';
        case 'ble':
            if (!(yield Ble::available())) return 'Bluetooth LE недоступен на этом устройстве';
            if ($check) return 'BLE поддерживается. Для поиска нужны Bluetooth и доступ к устройствам поблизости.';
            if (!(yield Ble::authorize())) return 'Разреши доступ к устройствам поблизости в настройках Surface Go.';
            if (!$ios && !(yield Ble::requestEnable())) return 'Bluetooth не включён. Включи его и повтори поиск.';
            return 'Найдено устройств: '.count(yield Ble::scan(5));
        case 'nfc':
            $enabled=yield Nfc::available();
            if ($check || $ios && !$enabled) return $enabled?'NFC включён':($ios?'NFC недоступен':'NFC выключен или отсутствует. Нажми «Запустить» для включения.');
            if (!$enabled && !(yield Native::request('nfc','requestEnable'))) return 'NFC выключен или отсутствует. Проверь настройки телефона.';
            $v=yield Nfc::inspect();
            return $v?'Тип: '.(((array)$v)['kind']??'неизвестен'):'Нет метки';
        default: return yield from extraProbe($id,$op,$ios);
    }
}

function visual(string $id, Closure $selected): Nsh {
    $size='w-full h-36';
    return match($id){
        'charts'=>Charts::bar('bars',array_map(fn($x,$y)=>compact('x','y'),range(1,5),[2,7,4,10,6]),'x','y',"$size fill-teal-500"),
        'math'=>Math::formula('formula','\frac{1}{2} + x^2',$size),
        'syntax'=>SyntaxHighlight::code('syntax-code','<?php echo "Surface";','php',$size),
        'emoji'=>EmojiPicker::view('picker',$selected,searchable:false,class:'w-full h-80'),
        'editor'=>Editor::view('code','echo 42;','php',class:$size),
        'rich'=>RichEditor::view('doc',class:$size),
        'terminal'=>Terminal::view('term',class:"$size bg-slate-950"),
    };
}

function launch(string $id,string $op,bool $ios,Closure $finish): void {
    $fail=static function(Throwable $e) use($finish,$id) {
        $reason=$e->getMessage();
        $finish(match(true) {
            str_contains($reason,'background_location_required')=>'В настройках приложения выбери точное местоположение и «Разрешить всегда», если согласен на фоновый доступ.',
            str_contains($reason,'does not support') && isset(array_merge(...array_values(EXTRA_GROUPS))[$id])=>'Открой этот проект через Surface Lab 50. В обычном Surface Go плагина нет.',
            str_contains($reason,'nfc.requestEnable')=>'В Surface Go 0.3.0 включи NFC вручную в шторке Android и повтори проверку.',
            str_contains($reason,'location.requestEnable')=>'В Surface Go 0.3.0 включи «Местоположение» вручную в шторке Android.',
            str_contains($reason,'Location services are disabled')=>'Включи «Местоположение» в шторке Android, вернись и повтори проверку.',
            str_contains($reason,'BLE scan failed: 2')=>'Android не зарегистрировал сканер. Выключи и включи Bluetooth, подожди 30 секунд и повтори поиск.',
            str_contains($reason,'Bluetooth disabled')=>'Включи Bluetooth и повтори поиск.',
            str_contains($reason,'NFC disabled')=>'Включи NFC в шторке Android и повтори проверку.',
            default=>'Ошибка: '.$reason,
        });
    };
    $callback=static fn(Closure $ok)=>static function($value=null,$error=null) use($ok,$finish,$fail){
        try {
            if ($error!==null) $finish('Ошибка: '.(is_string($error)?$error:'сервис недоступен'));
            else $ok($value);
        } catch(Throwable $e){$fail($e);}
    };
    $availability=$callback(fn($v)=>$finish($v?'Сервис доступен':'Сервис недоступен'));
    try {
        if (function_exists('labCatalog') && isset(array_merge(...array_values(labCatalog()))[$id])) {
            if ($id==='app-info') {
                Surface\AppInfo\AppInfo::current($callback(static function($info) use($finish) {
                    $finish($info===null?'Данные приложения недоступны':
                        ($info->displayName()??'Без названия').' · '.($info->versionLabel()??'Версия неизвестна'));
                }));
                return;
            }
            $steps=labCatalogProbe($id,labData());
        }
        switch ($id) {
            case 'push': Push::available($availability); return;
            case 'photos': Photos::pick($callback(fn($v)=>$finish($v?'Изображение получено':'Отмена')),1,256,0.6); return;
            case 'speech':
                if ($op==='check') { Speech::available($availability); return; }
                Speech::recognize($callback(fn($session)=>Speech::next($session,$callback(
                    fn($result)=>$finish('Событие: '.(((array)$result)['type']??'получено'))
                ))),'ru-RU',false);
                return;
            case 'editor': Editor::value('code',$callback(fn($v)=>$finish('Прочитано: '.strlen((string)$v).' байт'))); return;
            case 'rich': RichEditor::insertText('doc','Surface Lab ',$callback(fn()=>$finish('Проверь вставку'))); return;
            case 'terminal': Terminal::write('term',"\033[32mSurface Lab\033[0m\r\n",$callback(fn()=>$finish('Проверь зелёную строку'))); return;
        }
        $steps??=probe($id,$op,$ios);
        $next=static function($value=null) use(&$next,$steps,$finish,$fail){
            try {
                $request=func_num_args()===0?$steps->current():($value instanceof Throwable?$steps->throw($value):$steps->send($value));
                if (!$steps->valid()) { $finish($steps->getReturn()); return; }
                $request->then($next,$next);
            } catch(Throwable $e){$fail($e);}
        };
        $next();
    } catch(Throwable $e){$fail($e);}
}

function reportPath(string $os): string {
    if (!isset(OS[$os])) throw new InvalidArgumentException('Неизвестная система');
    return labData().'/'.$os.'.json';
}
function loadReport(string $os): array {
    $path=reportPath($os);
    return is_file($path)?json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR):[];
}
function btn(string $id,string $label,Closure $click,string $style='bg-slate-100 text-slate-800',bool $disabled=false): Button {
    return new Button($id,$label,$click,disabled:$disabled,class:"h-12 rounded-xl items-center justify-center font-medium $style");
}

$os=new Signal(labPlatform(),false);
$report=new Signal(loadReport($os->value),false);
$page=new Signal('',false);
$message=new Signal('',false);
$busy=new Signal(false,false);
$generation=0;
$open=static function(string $id) use($page,$busy,$message,&$generation){
    ++$generation;
    $page->value=$id;
    $busy->value=false;
    $message->value='';
};
$run=static function(string $op) use($os,$busy,$page,$message,&$generation,&$mark){
    if ($busy->value) return;
    $ticket=++$generation;
    $busy->value=true;
    $message->value='Ожидаю ответ устройства…';
    launch($page->value,$op,$os->value==='ios',static function(string $text) use(&$generation,$ticket,$busy,$message,$page,$mark){
        if ($ticket!==$generation) return;
        $busy->value=false;
        $message->value=$text;
    });
};
$all=array_merge(...array_values(labGroups()));
$standard=new Signal(false,false);
$mark=static function(string $grade) use($report,$os,$page,$open,$all,$message,$standard){
    $rows=$report->value;
    $rows[$page->value]=['test'=>$all[$page->value][0],'result'=>$grade,'time'=>date(DATE_ATOM)];
    $path=reportPath($os->value);
    if (!file_put_contents("$path.tmp",json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX)
        || !rename("$path.tmp",$path)) { $message->value='Не удалось сохранить отчёт'; return; }
    $report->value=$rows;
    $remaining=array_diff_key($standard->value?array_merge(...array_values(GROUPS)):$all,$rows);
    $open(array_key_first($remaining)??'report');
};
$autoLog=new Signal([],false);
if(getenv('LAB_OS')==='usb') {
    $open(!isset($report->value['firebase'])?'firebase':(isset($report->value['keys'])?'report':'keys'));
    $checkFile=labData().'/check-fcm.tmp';
    $cleanup=labData().'/stop-fcm.tmp';
    $googleTest=labData().'/check-google.tmp';
    $keyTest=labData().'/check-keys.tmp';
    $sentryTest=labData().'/check-sentry.tmp';
    if (is_file($sentryTest) && unlink($sentryTest)) {
        $open('crash');
        $run('run');
    } elseif (is_file($keyTest) && unlink($keyTest)) {
        $open('keys');
        $busy->value=true;
        $message->value='Подтверди создание тестового ключа';
        $ticket=$generation;
        launch('keys','run',false,static function(string $text) use(&$generation,$ticket,$busy,$message,$mark){
            if ($ticket!==$generation) return;
            $busy->value=false;
            $message->value=$text;
            if ($text==='Passkeys: вход проверен') $mark('pass');
        });
    } elseif (is_file($googleTest) && unlink($googleTest)) {
        $open('social');
        $busy->value=true;
        $message->value='Выбери тестовый аккаунт Google';
        $ticket=$generation;
        launch('social','run',false,static function(string $text) use(&$generation,$ticket,$busy,$message,$mark){
            if ($ticket!==$generation) return;
            $busy->value=false;
            $message->value=$text;
            if ($text==='Google Sign-In: токен проверен') $mark('pass');
        });
    } elseif (is_file($cleanup) && unlink($cleanup)) {
        Surface\Firebase\Firebase::unregister()->then(static function($ok) use($open,$message){
            if ($ok!==true) { $message->value='Отключение не подтверждено'; return; }
            $file=labData().'/fcm.tmp';
            if (is_file($file)) unlink($file);
            $open('report');
        },fn($e)=>$message->set($e->getMessage()));
    } elseif (is_file($checkFile) && unlink($checkFile)) {
        $check=static function(int $left) use(&$check,$message,$mark,$page){
            Surface\Firebase\Firebase::nextEvent()->then(static function($v) use(&$check,$left,$message,$mark,$page) {
                $event=(array)$v;
                if (($event['title']??'')==='Surface Lab 50' && ($event['body']??'')==='FCM test · 5027') {
                    if ($page->value==='firebase') $mark('pass');
                    return;
                }
                if ($v && $left>1) $check($left-1);
                else $message->value='Тестовое сообщение пока не получено';
            },fn($e)=>$message->set($e->getMessage()));
        };
        $check(5);
    }
}
$trigger=labData().'/run-android.tmp';
if (getenv('LAB_OS')==='android' && is_file($trigger) && ($mode=trim(file_get_contents($trigger))) && unlink($trigger)){
    if ($mode==='hide-demo') {
        $open('admob');
        Surface\AdMob\AdMob::hideBanner()->then(
            static function() use($mark,$page,$open){
                if ($page->value==='admob') {
                    $mark('pass');
                    $open('report');
                }
            },
            static fn(Throwable $e)=>$message->set($e->getMessage())
        );
    } elseif ($mode==='verify-keys') {
        $open('admob');
        Native::request('passkeys','authenticate',['rpId'=>'lab.invalid','challenge'=>''])->then(
            static fn()=>recordAuto('keys','Неожиданный ответ'),
            static function(Throwable $e) use($message){
                $valid=str_ends_with($e->getMessage(),'invalid_request');
                $status=$valid?'Passkeys: пустой запрос отклонён':'Passkeys: отклонение не подтверждено';
                $message->value=$status;
                $path=labData().'/services-android.json';
                $checks=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
                $checks['keys']=$status;
                file_put_contents($path,json_encode($checks,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),LOCK_EX);
            }
        );
    } elseif ($mode==='location') {
        $open('location');
        $run('enable');
    } elseif (in_array($mode,['ble','target'],true)) {
        $open($mode);
        $run('run');
    } elseif ($mode==='services') {
        $page->value='services';
        startAuto($mode);
    } else {
        $page->value='automatic';
        if ($mode==='player' && is_file(labData().'/auto-android.json')) $autoLog->value=json_decode(file_get_contents(labData().'/auto-android.json'),true);
        startAuto($mode);
    }
}
App::colorScheme('light');
App::run(static function() use($os,$report,$page,$run,$message,$busy,$open,$mark,$standard,$autoLog): Column {
    if ($page->value==='automatic') {
        return new Column('auto',[
            new Text('title','Surface Lab · Автопроверка',class:'font-bold text-lg'),
            new Text('step','Ответов: '.count($autoLog->value).' / 11'),
            Editor::view('code','test','php',class:'w-full h-24'),
            RichEditor::view('doc',class:'w-full h-24'),
            Terminal::view('term',class:'w-full h-24 bg-slate-950'),
            btn('back','К списку',fn()=>$open('')),
        ],class:'w-full flex-1 p-4 gap-3 bg-white text-slate-900');
    }
    $groups=$standard->value?GROUPS:labGroups();
    $all=array_merge(...array_values($groups));
    if ($page->value==='services') {
        $labels=['events'=>'Геозона','remove'=>'Очистка','firebase'=>'Firebase','crash'=>'Sentry','capture'=>'Без сбора','iap'=>'Магазин','stripe'=>'Stripe','social'=>'Google','keys'=>'Passkeys'];
        $items=[];
        foreach($autoLog->value as $key=>$text) $items[]=new Text('status-'.$key,($labels[$key]??$key).' · '.$text,class:'text-sm text-slate-800');
        return new Column('service-checks',[
            new Text('title','Проверки сервисов · '.count($items).'/9',class:'text-xl font-bold'),
            new Text('explain','Stripe, Google и Passkeys: проверка отказа на некорректные данные. Вход и оплата не выполняются.',class:'text-sm text-slate-600'),
            ...$items,
            btn('demo','Перейти к AdMob',fn()=>$open('admob'),'bg-teal-700 text-white'),
            btn('back','К списку',fn()=>$open('')),
        ],class:'flex-1 p-4 gap-3 bg-white text-slate-900');
    }
    $id=$page->value;
    $rows=array_intersect_key($report->value,$all);
    $counts=array_count_values(array_column($rows,'result'));
    $title=$all[$id][0]??($id==='report'?'Результаты':'Surface Lab');
    $top=[
        new Row('eyebrow',[
            new Text('platform',OS[$os->value],class:'flex-1 font-semibold text-teal-700'),
            new Text('count',count($rows).' / '.count($all),class:'font-mono text-slate-600'),
        ],class:'w-full items-center'),
        new Text('headline',$title,fontSize:26,class:'font-bold text-slate-950'),
    ];
    $body=[]; $footer=[];
    if ($id==='' || $id==='report') {
        $body[]=new Text('stats','Прошло '.($counts['pass']??0).'    Ошибок '.($counts['fail']??0).'    Пропусков '.($counts['skip']??0),class:'text-sm text-slate-600');
        if ($id==='') {
            $body[]=new Text('mode-hint',$standard->value?'Обычный Surface Go · 33 проверки':'Surface Lab · первые 17 проверок для Dev Client',class:'text-sm text-teal-700');
            $body[]=btn('standard',$standard->value?'Показать все '.count(array_merge(...array_values(labGroups()))):'Только Surface Go · 33',fn()=>$standard->set(!$standard->value));
            $body[]=new Text('privacy',getenv('SURFACE_PREVIEW_HOST')==='1'
                ?'Используй тестовые данные: ответы идут на ПК по HTTP. В отчёте сохраняются только оценки и время.'
                :'Автономное приложение. В отчёте сохраняются только оценки и время.',class:'text-sm text-slate-600');
            $next=array_key_first(array_diff_key($all,$rows));
            if ($next) $body[]=btn('start',($rows?'Продолжить':'Начать').'  →  '.$all[$next][0],fn()=>$open($next),'bg-teal-700 text-white');
        } else {
            $body[]=new Text('saved','Файл отчёта: '.reportPath($os->value).'. Нажми на проверку, чтобы изменить оценку.',class:'text-sm text-slate-600');
        }
        foreach ($groups as $group=>$items) {
            $body[]=new Text('group-'.array_key_first($items),$group,class:'mt-3 font-semibold text-lg text-slate-900');
            foreach ($items as $key=>[$label]) {
                $grade=$rows[$key]['result']??'';
                $style=match($grade){'pass'=>'bg-teal-50 text-teal-800','fail'=>'bg-red-50 text-red-800','skip'=>'bg-amber-50 text-amber-800',default=>'bg-slate-100 text-slate-800'};
                $body[]=btn("test-$key",$label.'   ·   '.(MARKS[$grade]??'—'),fn()=>$open($key),$style);
            }
        }
        $footer[]=btn('navigate',$id===''?'Результаты':'Все проверки',fn()=>$open($id===''?'report':''),'flex-1 bg-slate-900 text-white');
    } else {
        $body[]=new Text('hint',$all[$id][1],class:'text-base text-slate-700');
        if ($os->value==='ios' && in_array($id,['nfc','ble','camera','haptics','qr'],true))
            $body[]=new Text('limit','Нужно физическое устройство. Отметь «Пропуск».',class:'text-amber-800');
        if (in_array($id,VISUAL,true)) $body[]=visual($id,fn()=>$message->value='Выбор получен');
        if ($id==='location' && $os->value==='android') $body[]=btn('do-enable','Включить местоположение',fn()=>$run('enable'),disabled:$busy->value);
        foreach(actions($id) as $op=>$label) $body[]=btn("do-$op",$label,fn()=>$run($op),$op==='run'?'bg-teal-700 text-white':'bg-slate-100 text-slate-900',$busy->value);
        $body[]=new Text('response',$message->value?:'Проверь результат вручную и выбери оценку внизу.',class:'rounded-xl bg-slate-100 p-4 text-slate-800');
        $body[]=btn('back','К списку',fn()=>$open(''));
        foreach(MARKS as $grade=>$label) $footer[]=btn("mark-$grade",$label,fn()=>$mark($grade),'flex-1 '.match($grade){
            'pass'=>'bg-teal-700 text-white','fail'=>'bg-red-100 text-red-800','skip'=>'bg-slate-100 text-slate-800'
        });
    }
    return new Column('lab',[
        new Column('header',$top,class:'px-5 pt-4 pb-3 gap-1 border-b border-slate-200'),
        in_array($id,['editor','rich','terminal'],true)
        ? new Column('fixed-'.$id,$body,class:'flex-1 min-h-0 w-full p-4 gap-2')
        : new Nsh('scroll-'.($id?:'home'),'Scroll',children:[
            new Column('content',$body,class:'w-full p-5 gap-3'),
        ],class:'flex-1 min-h-0 w-full'),
        new Row('footer',$footer,class:'w-full px-4 py-3 gap-2 border-t border-slate-200'),
    ],class:'flex-1 w-full bg-white text-slate-900');
},'Surface Lab',390,810);
