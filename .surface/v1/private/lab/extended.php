<?php
declare(strict_types=1);

use Surface\{AdMob\AdMob, CrashReporting\CrashReporting, DeepLinks\DeepLinks,
    DocumentScanner\DocumentScanner, Firebase\Firebase, Geofencing\Geofencing,
    LiveActivities\LiveActivities, Location\Location, MediaPipeline\MediaPipeline,
    MediaPlayer\MediaPlayer, OfflineSync\OfflineSync, Passkeys\Passkeys, Permissions\Permissions,
    InAppPurchases\InAppPurchases, Screenshots\Screenshots, Share\Share, ShareTarget\ShareTarget,
    SocialAuth\SocialAuth, SQLite\SQLite, Storage, Stripe\Stripe, Widgets\Widgets};

const EXTRA_GROUPS = [
    'Dev Client · данные и медиа'=>[
        'sqlite'=>['SQLite','Запись случайного значения, чтение и удаление в отдельной коллекции.'],
        'sync'=>['Offline Sync','PHP на ПК: локальная очередь, имитация ответа сервера и удаление записи.'],
        'pipeline'=>['Обработка фото','Снимок этого экрана будет уменьшен до 480 пикселей на устройстве. Проверь JPEG в меню отправки.'],
        'scan'=>['Сканер документов','Сними лист с надписью SURFACE. Распознанный текст передаётся на ПК. Нужны Google Play Services.'],
        'player'=>['Медиаплеер','Укажи адрес своего тестового видео без звука в LAB_VIDEO_URL. Проверь паузу и позицию, затем останови.'],
    ],
    'Dev Client · система'=>[
        'live'=>['Live Activities','На Android проверь уведомление с прогрессом 20%, затем 80%. Заверши его.'],
        'widgets'=>['Виджеты','Закрепи виджет на рабочем столе и проверь обновление времени.'],
        'links'=>['Deep Links','Открой тестовую ссылку из README. Проверка забирает первую ссылку из очереди.'],
        'target'=>['Приём файлов','Поделись тестовым текстом Surface Lab через «Surface Lab 50». Текст попадёт на ПК.'],
        'fence'=>['Геозоны','Только с твоего согласия: точное местоположение → Разрешить всегда. Координаты идут на ПК. Выйди из зоны 150 м, проверь события и удали зону.'],
    ],
    'Dev Client · сервисы'=>[
        'admob'=>['AdMob','Тестовый баннер Google. Нажимай только при согласии на подключение к Google Mobile Ads.'],
        'firebase'=>['Firebase','Проверка FCM через USB. Регистрация подключит приложение к Firebase. Токен остаётся на ПК до отключения.'],
        'iap'=>['Покупки','Только запрос товара из каталога магазина. Оплата не запускается.'],
        'crash'=>['Crash Reporting','Отключение SDK или отправка тестового исключения в настроенный тестовый Sentry. Приложение не упадёт.'],
        'stripe'=>['Stripe','Только тестовый PaymentIntent. Открой форму и закрой без оплаты.'],
        'social'=>['Google Sign-In','Выбери тестовый аккаунт. ПК проверит подпись и параметры ответа через USB. Токен не сохраняется.'],
        'keys'=>['Passkeys','Создай ключ для Surface Lab 50 и подтверди вход. Проверка на ПК через USB. Тестовый ключ останется в менеджере паролей.'],
    ],
];

function extraActions(string $id):array {
    return match($id){
        'keys'=>['run'=>'1. Создать тестовый ключ','login'=>'2. Войти с ключом'],
        'firebase'=>['run'=>'Разрешение на уведомления','register'=>'Подключить FCM','read'=>'Проверить сообщение','unregister'=>'Отключить FCM'],
        'player'=>['run'=>'Воспроизвести','pause'=>'Пауза','resume'=>'Продолжить','status'=>'Позиция','stop'=>'Стоп'],
        'live'=>['run'=>'Начать','update'=>'До 80%','end'=>'Завершить'],
        'widgets'=>['pin'=>'Закрепить','run'=>'Обновить'],
        'fence'=>['run'=>'Добавить зону','events'=>'Забрать события','remove'=>'Удалить зону'],
        'target'=>['run'=>'Проверить входящие','remove'=>'Удалить проверенный текст'],
        'admob'=>['run'=>'Согласен · показать демо','hide'=>'Скрыть'],
        'crash'=>['disable'=>'Отключить сбор','run'=>'Отправить тест в Sentry'],
        default=>['run'=>'Запустить проверку'],
    };
}

function labVideo(): string {
    $url=getenv('LAB_VIDEO_URL');
    if (!$url || !str_starts_with($url,'https://')) throw new RuntimeException('Укажи HTTPS-адрес тестового видео в LAB_VIDEO_URL');
    return $url;
}

function extraProbe(string $id,string $op,bool $ios):Generator {
    static $live=null,$inbox=null;
    $path=labData().'/services.json';
    $cfg=is_file($path)?json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR):[];
    $nonce=fn()=>rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
    switch($id){
        case 'sqlite':
            $x=bin2hex(random_bytes(8));
            yield SQLite::batch('SurfaceLab',[$x=>['test'=>$x]]);
            $row=(array)(yield SQLite::get('SurfaceLab',$x));
            yield SQLite::batch('SurfaceLab',[$x=>null]);
            $after=yield SQLite::get('SurfaceLab',$x);
            $read=(array)($row['value']??[]);
            return ($read['test']??null)===$x && $after===null?'Запись совпала и удалена':'Ошибка сравнения';
        case 'sync':
            $store=new OfflineSync(new Storage('SurfaceLab'),$ios?'ios':'android');
            $ack=fn($cursor,$mutations)=>['cursor'=>bin2hex(random_bytes(8)),'ack'=>array_column($mutations,'id'),'changes'=>[]];
            $store->put('lab',['title'=>'Surface']);
            $queued=$store->pending()>0;
            $store->sync($ack);
            $read=$store->get('lab');
            $store->delete('lab');
            $store->sync($ack);
            return $queued && $read===['title'=>'Surface'] && !$store->pending() && $store->get('lab')===null?'Очередь подтверждена и очищена':'Ошибка синхронизации';
        case 'pipeline':
            $image=yield Screenshots::capture();
            if (!$image) return 'Снимок не получен';
            $jpeg=(array)(yield MediaPipeline::photo($image,480,80));
            if (empty($jpeg['path']) || empty($jpeg['bytes'])) return 'Нет результата обработки';
            yield Share::files([$jpeg['path']]);
            return 'JPEG · '.$jpeg['bytes'].' байт';
        case 'scan':
            $pages=yield DocumentScanner::scan();
            if (!$pages) return 'Нет страниц или отмена';
            $text=((array)$pages[0])['text']??'';
            return stripos($text,'surface')!==false?'Распознано SURFACE':'Страница получена, SURFACE не найдено';
        case 'player':
            if ($op==='status'){
                $s=(array)(yield MediaPlayer::status());
                if (!isset($s['milliseconds'])) return 'Нет активного плеера';
                return ($s['failed']?'Сбой':($s['playing']?'Играет':'Пауза')).' · '.round($s['milliseconds']/1000,1).' с';
            }
            yield match($op){
                'pause'=>MediaPlayer::pause(),'resume'=>MediaPlayer::resume(),'stop'=>MediaPlayer::stop(),
                default=>MediaPlayer::play(labVideo(),true),
            };
            return 'Проверь видео и позицию';
        case 'live':
            if ($op==='run'){
                if ($live) return 'Сначала заверши текущую активность';
                if (!$ios){
                    $access=(array)(yield Permissions::request('android.permission.POST_NOTIFICATIONS'));
                    if (!($access['granted']??false)) return 'Нет разрешения';
                }
                $live=yield LiveActivities::start('Surface Lab',0.2);
                return $live?'Проверь 20%':'Не запущено';
            }
            if (!$live) return 'Сначала начни активность';
            if ($op==='update'){yield LiveActivities::update($live,'Surface Lab',0.8);return 'Проверь 80%';}
            yield LiveActivities::end($live);
            $live=null;
            return 'Проверь исчезновение уведомления';
        case 'widgets':
            if ($op==='pin') return (yield Widgets::pin())?'Подтверди закрепление':'Добавь виджет вручную';
            $time=date('H:i:s');
            yield Widgets::update('Surface Lab',$time);
            return 'Ищи время '.$time;
        case 'links':
            $url=yield DeepLinks::next();
            return !$url?'Очередь пуста':($url==='dev.surfacephp.lab50://open/lab'?'Тестовая ссылка получена':'Получена другая ссылка');
        case 'target':
            if ($op==='remove'){
                if (!$inbox) return 'Сначала проверь текст Surface Lab';
                $ok=yield ShareTarget::remove($inbox);
                $inbox=null;
                return $ok?'Удалено':'Не удалено';
            }
            $item=(array)(yield ShareTarget::peek());
            $inbox=trim($item['text']??'')==='Surface Lab' && empty($item['files'])?$item['id']:null;
            return !$item?'Пусто':($inbox?'Текст совпал':'Получены другие данные');
        case 'fence':
            if ($op==='remove') return (yield Geofencing::remove('lab150'))?'Зона удалена':'Не удалено';
            if ($op==='events'){
                $events=yield Geofencing::drain();
                return implode(', ',array_column($events,'event'))?:'Событий пока нет';
            }
            $pos=(array)(yield Location::current());
            if (!isset($pos['latitude'],$pos['longitude'])) return 'Нет координат';
            return (yield Geofencing::add('lab150',$pos['latitude'],$pos['longitude']))?'Зона активна до удаления':'Не добавлено';
        case 'admob':
            if ($op==='hide'){yield AdMob::hideBanner();return 'Проверь исчезновение баннера';}
            yield AdMob::initialize();
            yield AdMob::banner();
            return 'Проверь пометку Test Ad';
        case 'firebase':
            if ($op==='run') return (yield Firebase::requestPermission())?'Разрешено · доставка не проверена':'Уведомления запрещены';
            if (getenv('LAB_OS')!=='usb') return 'Подключись через USB QR';
            $tokenPath=labData().'/fcm.tmp';
            if ($op==='register'){
                $token=yield Firebase::register();
                if (!is_string($token) || strlen($token)<20) return 'Нет токена';
                file_put_contents($tokenPath,$token,LOCK_EX);
                chmod($tokenPath,0600);
                return 'FCM подключён. Оставь Lab на экране до получения сообщения.';
            }
            if ($op==='unregister'){
                yield Firebase::unregister();
                if (is_file($tokenPath)) unlink($tokenPath);
                return 'FCM отключён';
            }
            $event=(array)(yield Firebase::nextEvent());
            if (!$event) return 'Сообщений пока нет';
            return ($event['title']??'')==='Surface Lab 50' && ($event['body']??'')==='FCM test · 5027'
                ?'Получено тестовое сообщение 5027':'Другое событие · проверь ещё раз';
        case 'iap':
            $product=$cfg['product']??'surface.lab.demo';
            try {
                $item=yield InAppPurchases::product($product);
            } catch (Surface\NativePluginException $e) {
                if (!str_contains($e->getMessage(),'product_unavailable')) throw $e;
                $store=$ios?'App Store':'Google Play';
                return "$store не вернул товар «$product». Проверь ID, публикацию и доступ тестировщика. Без тестового товара выбери «Пропуск».";
            }
            return $item?'Карточка получена':'Товар отсутствует в каталоге';
        case 'crash':
            if ($op==='disable'){yield CrashReporting::disable();return 'Сбор отключён';}
            if (getenv('LAB_OS')!=='usb') return 'Для отправки тестового события подключись через USB QR';
            if (empty($cfg['dsn'])) return 'Нужен тестовый Sentry DSN в .surface/lab/services.json';
            yield CrashReporting::enable($cfg['dsn']);
            try {$eventId=yield CrashReporting::capture(new RuntimeException('Surface Lab'));}
            catch(Throwable $e){yield CrashReporting::disable();throw $e;}
            yield CrashReporting::disable();
            if (is_string($eventId) && preg_match('/^[a-f0-9]{32}$/D',$eventId) && trim($eventId,'0')!=='')
                file_put_contents(labData().'/sentry-event.tmp',$eventId,LOCK_EX);
            return 'Проверь событие в Sentry';
        case 'stripe':
            if (getenv('LAB_OS')!=='usb') return 'Для Stripe подключись через USB QR';
            if (!str_starts_with($cfg['publishableKey']??'','pk_test_') || empty($cfg['clientSecret'])) return 'Нужны тестовые publishableKey и clientSecret в .surface/lab/services.json';
            try {
                $v=yield Stripe::present($cfg['publishableKey'],$cfg['clientSecret'],'Surface Lab');
            } catch (Surface\NativePluginException $e) {
                if ($e->reason!=='cancelled') throw $e;
                return 'Тестовая форма закрыта без оплаты. Если она загрузилась, отметь «Прошло».';
            }
            return is_string($v)?$v:'Проверь результат в тестовом кабинете';
        case 'social':
            if (empty($cfg['clientId'])) return 'Нужен тестовый Google clientId в .surface/lab/services.json';
            if (getenv('LAB_OS')!=='usb') return 'Для входа подключись через USB QR';
            if (!is_file(labData().'/oauth/vendor/autoload.php')) return 'В .surface/lab/oauth нужен firebase/php-jwt для проверки ответа';
            $challenge=$nonce();
            $response=(array)(yield SocialAuth::google($cfg['clientId'],$challenge));
            try {
                $keys=googleLabKeys();
                $claims=\Firebase\JWT\JWT::decode($response['idToken']??'',$keys);
                if (!in_array($claims->iss??null,['accounts.google.com','https://accounts.google.com'],true)
                    || ($claims->aud??null)!==$cfg['clientId'] || ($claims->nonce??null)!==$challenge
                    || empty($claims->sub) || !isset($claims->exp)) return 'Данные ответа Google не совпали';
            } catch(Throwable) { return 'Не удалось проверить подпись или срок действия ответа Google'; }
            return 'Google Sign-In: токен проверен';
        case 'keys':
            if (getenv('LAB_OS')!=='usb') return 'Для проверки подключись через USB QR';
            if (getenv('SURFACE_PREVIEW_HOST')!=='1' || !is_file(__DIR__.'/verify-key.php')
                || !is_file(labData().'/webauthn/vendor/autoload.php')) return 'Установи проверку WebAuthn на хосте перед созданием ключа';
            $rp=getenv('LAB_RP_ID');
            if (!$rp || !preg_match('/^[0-9a-f]{64}$/iD',getenv('LAB_CERT_SHA256')?:'')) return 'Нужны LAB_RP_ID и LAB_CERT_SHA256 для тестовой сборки';
            $challenge=$nonce();
            $keyFile=labData().'/lab-public-key.json';
            if ($op==='run') {
                $user=$nonce();
                $reg=yield Passkeys::register($rp,'Surface Lab 50',$challenge,$user,'lab-test','Surface Lab Test');
                $saved=verifyLabKey($reg,$challenge,null,$user);
                storeLabKey($keyFile,$saved);
                return 'Тестовый ключ создан. Теперь нажми «2. Войти с ключом».';
            }
            if (!is_file($keyFile)) return 'Сначала создай ключ Surface Lab Test';
            $saved=json_decode(file_get_contents($keyFile),true,flags:JSON_THROW_ON_ERROR);
            if (!isset($saved['user'],$saved['backupEligible'],$saved['origin'],$saved['rp'])) return 'Создай новый тестовый ключ с проверкой пользователя';
            $auth=yield Passkeys::authenticate($rp,$challenge);
            if (((array)$auth)['id']!==$saved['id']) return 'Выбери ключ Surface Lab Test';
            $result=verifyLabKey($auth,$challenge,$saved);
            if (($result['verified']??false)!==true || !is_int($result['counter']??null)) return 'Проверка не пройдена';
            storeLabKey($keyFile,['counter'=>$result['counter']]+$saved,$saved);
            return 'Passkeys: вход проверен';
        default: throw new LogicException($id);
    }
}

function storeLabKey(string $path,array $record,?array $previous=null):void {
    $lock=fopen($path.'.lock','c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Не удалось заблокировать запись ключа');
    try {
        if ($previous!==null && json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR)!==$previous)
            throw new RuntimeException('Запись ключа уже обновлена, повтори вход');
        $tmp=tempnam(dirname($path),'.key-');
        $raw=json_encode($record,JSON_THROW_ON_ERROR);
        if (!$tmp || file_put_contents($tmp,$raw)!==strlen($raw) || !rename($tmp,$path))
            throw new RuntimeException('Не удалось сохранить открытый ключ');
    } finally {
        if (!empty($tmp) && is_file($tmp)) unlink($tmp);
        fclose($lock);
    }
}

function verifyLabKey($credential,string $challenge,?array $previous,?string $user=null):array {
    $input=json_encode(compact('credential','challenge','previous','user'),JSON_THROW_ON_ERROR);
    if (strlen($input)>131072) throw new RuntimeException('Слишком большой ответ WebAuthn');
    if (!is_file(__DIR__.'/verify-key.php')) throw new RuntimeException('WebAuthn недоступен: отсутствует проверка ключа');
    $proc=proc_open([PHP_BINARY,__DIR__.'/verify-key.php'],
        [['pipe','r'],['pipe','w'],['file','/dev/null','w']],$pipes);
    if (!$proc) throw new RuntimeException('WebAuthn недоступен');
    fwrite($pipes[0],$input);
    fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc)!==0) throw new RuntimeException('WebAuthn: ответ не прошёл проверку');
    return json_decode($out,true,flags:JSON_THROW_ON_ERROR);
}

function googleLabKeys(): array {
    require_once labData().'/oauth/vendor/autoload.php';
    $ch=curl_init('https://www.googleapis.com/oauth2/v1/certs');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FAILONERROR=>true,CURLOPT_TIMEOUT=>6]);
    $certs=json_decode(curl_exec($ch),true,flags:JSON_THROW_ON_ERROR);
    return array_map(fn($cert)=>new \Firebase\JWT\Key($cert,'RS256'),$certs);
}
