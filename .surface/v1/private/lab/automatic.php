<?php
declare(strict_types=1);
use Surface\{Native, Signal, Text, Column, Editor\Editor, RichEditor\RichEditor, Terminal\Terminal};

function serviceChecks(): Generator {
    global $autoLog;
    $checks=[
        'events'=>fn()=>Surface\Geofencing\Geofencing::drain(),
        'remove'=>fn()=>Surface\Geofencing\Geofencing::remove('lab150'),
        'firebase'=>fn()=>Surface\Firebase\Firebase::requestPermission(),
        'crash'=>fn()=>Surface\CrashReporting\CrashReporting::disable(),
        'capture'=>fn()=>Surface\CrashReporting\CrashReporting::capture(new RuntimeException('Lab')),
        'iap'=>fn()=>Surface\InAppPurchases\InAppPurchases::product('surface.lab.demo'),
        'stripe'=>fn()=>Native::request('stripe','present',['publishableKey'=>'pk_test_lab','clientSecret'=>'','merchant'=>'Lab']),
        'social'=>fn()=>Native::request('social_auth','google',['clientId'=>'','nonce'=>'']),
        'keys'=>fn()=>Native::request('passkeys','authenticate',['rpId'=>'lab.invalid','challenge'=>'']),
    ];
    foreach ($checks as $id=>$create) {
        try {
            $value=yield $create();
            $text=match($id){
                'events'=>'Переходов lab150: '.count(array_filter($value,fn($v)=>((array)$v)['id']==='lab150')),
                'remove'=>$value===true?'Тестовая зона удалена':'Удаление не подтверждено',
                'firebase'=>$value===true?'Уведомления разрешены, FCM не проверен':'Нет разрешения',
                'crash'=>$value===true?'Sentry отключён':'Отключение не подтверждено',
                'iap'=>$value?'Товар найден':'Товар не найден',
                default=>'Неожиданный ответ',
            };
        } catch(Throwable $e) {
            $text=substr(strrchr($e->getMessage(),':')?:': ошибка',2);
        }
        $autoLog->value[$id]=$text;
        file_put_contents(labData().'/services-android.json',json_encode($autoLog->value,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),LOCK_EX);
    }
}

function checkPlayer(): Generator {
    yield Surface\MediaPlayer\MediaPlayer::play(labVideo(), true);
    try {
        $result='Не подтверждено воспроизведение';
        for ($i=0;$i<35;$i++){
            $status=(array)(yield Surface\MediaPlayer\MediaPlayer::status());
            if ($status['failed']??false) { $result='Ошибка загрузки аудио'; break; }
            if (($status['playing']??false) && $status['milliseconds']>350){
                yield Surface\MediaPlayer\MediaPlayer::pause();
                $paused=(array)(yield Surface\MediaPlayer\MediaPlayer::status());
                if (($paused['playing']??null)===false) $result='Плеер: воспроизведение и пауза · '.$paused['milliseconds'].' мс';
                break;
            }
        }
    } catch(Throwable $e) {
        yield Surface\MediaPlayer\MediaPlayer::stop();
        throw $e;
    }
    yield Surface\MediaPlayer\MediaPlayer::stop();
    return $result;
}
function automaticTests(string $mode): Generator {
    $device=(array)(yield Native::request('device','info'));
    if (($device['platform']??'')!=='android') throw new RuntimeException('Android only');
    if ($mode==='services') {yield from serviceChecks();return;}
    if ($mode==='player'){
        recordAuto('player',yield from checkPlayer());
        return;
    }
    $tests=[
        'sqlite'=>fn()=>probe('sqlite','run',false),
        'sync'=>fn()=>probe('sync','run',false),
        'links'=>fn()=>probe('links','run',false),
        'pipeline'=>static function(){
            $png=yield Native::request('screenshots','capture');
            if (!is_string($png)||!str_ends_with($png,'.png')) return 'Нет PNG';
            $v=(array)(yield Surface\MediaPipeline\MediaPipeline::photo($png,480,80));
            return ($v['mime']??'')==='image/jpeg' && ($v['bytes']??0)>0?'PNG → JPEG · '.$v['bytes'].' байт':'Ошибка JPEG';
        },
        'widgets'=>static function(){
            $n=yield Surface\Widgets\Widgets::update('Surface Lab','Проверка');
            return 'Обновлено виджетов: '.(int)$n;
        },
        'player'=>fn()=>probe('player','status',false),
        'crash'=>fn()=>probe('crash','disable',false),
        'iap'=>fn()=>probe('iap','run',false),
    ];
    foreach ($tests as $id=>$test) {
        try { $text=yield from $test(); }
        catch(Throwable $e) { $text='Ошибка: '.$e->getMessage(); }
        recordAuto($id,$text);
    }
}

function recordAuto(string $id,string $text):void {
    global $autoLog;
    $autoLog->value[$id]=$text;
    file_put_contents(labData().'/auto-android.json',json_encode($autoLog->value,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),LOCK_EX);
}
function autoComponents():void {
    $check=static function($id,$result,$error){
        recordAuto($id,$error!==null?'Ошибка: '.$error:(str_contains(json_encode($result),'Lab42')?'Запись и чтение совпали':'Нет тестовой строки'));
    };
    Editor::setValue('code','Lab42',static function($v,$e)use($check){
        if ($e!==null) $check('editor',null,$e);
        else Editor::value('code',fn($v,$e)=>$check('editor',$v,$e));
    });
    RichEditor::insertText('doc','Lab42',static function($v,$e)use($check){
        if ($e!==null) $check('rich',null,$e);
        else RichEditor::document('doc',fn($v,$e)=>$check('rich',$v,$e));
    });
    Terminal::write('term',"\033[92mLab42\033[0m\r\n",static function($v,$e)use($check){
        if ($e!==null) $check('terminal',null,$e);
        else Terminal::text('term',fn($v,$e)=>$check('terminal',$v,$e));
    });
}
function startAuto(string $mode):void {
    $g=automaticTests($mode);
    $advance=static function($v=null) use($g,&$advance,$mode){
        try {
            $request=!func_num_args()?$g->current():($v instanceof Throwable?$g->throw($v):$g->send($v));
            if ($g->valid()) $request->then($advance,$advance);
            elseif ($mode!=='services') autoComponents();
        } catch(Throwable $e){recordAuto('error',$e->getMessage());}
    };
    $advance();
}
