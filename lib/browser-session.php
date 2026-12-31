<?php
declare(strict_types=1);

final class PartnerBrowserSession
{
    // Refresh on authenticated use, including after closing and reopening the browser.
    private const WINDOW = 365 * 86400;

    private static function browser(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'
            && strpos($_SERVER['HTTP_USER_AGENT']??'', 'GhadirPartnerNative/')!==0;
    }

    private static function directory(): string
    {
        return dirname(__DIR__,2).'/gp-web-'.session_name();
    }

    private static function configure(): void
    {
        if (session_save_path(self::directory())===false ||
            ini_set('session.use_strict_mode','1')===false ||
            ini_set('session.gc_maxlifetime',(string)self::WINDOW)===false) {
            throw new RuntimeException('Browser storage unavailable');
        }
    }

    public static function prepare(): void
    {
        $id=$_COOKIE[session_name()]??null;
        if (self::browser() && is_string($id) && preg_match('/^[A-Za-z0-9,-]{16,256}$/D',$id)
            && is_file(self::directory().'/sess_'.$id)) self::configure();
    }

    private static function binding(array $user): string
    {
        return hash('sha256',serialize([session_name(),(int)$user['id'],(int)($user['customer_id']??0),
            $user['password_hash'],$user['roles']??[]]));
    }

    public static function valid($user): bool
    {
        if (!isset($_SESSION['gp_browser'])) return true;
        return self::browser() && is_array($user) && !empty($user['active']) && !empty($user['password_hash'])
            && (int)($_SESSION['gp_browser_seen']??0)>=time()-self::WINDOW
            && hash_equals($_SESSION['gp_browser'],self::binding($user));
    }

    public static function renew(array $user): void
    {
        if (!self::browser() || empty($user['active']) || empty($user['password_hash']) ||
            empty($user['id']) || (int)($_SESSION['uid']??0)!==(int)$user['id']) return;
        if (!isset($_SESSION['gp_browser'])) {
            // Rotate once at account bootstrap, never from parallel background requests.
            $base=session_get_cookie_params()['path'].'api/';
            if (!in_array(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH),[$base.'me',$base.'bootstrap'],true)) return;
            $dir=self::directory();
            if ((!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) ||
                is_link($dir) || !is_writable($dir) || session_module_name()!=='files') return;
            $state=$_SESSION;
            if (!session_destroy()) throw new RuntimeException('Cannot rotate session');
            unset($_COOKIE[session_name()]);
            session_id('');
            self::configure();
            if (!session_start()) throw new RuntimeException('Cannot start browser session');
            $_SESSION=$state;
            $_SESSION['gp_browser']=self::binding($user);
        }
        $_SESSION['gp_browser_seen']=time();
        $params=session_get_cookie_params();
        setcookie(session_name(),session_id(),['expires'=>time()+self::WINDOW,'path'=>$params['path'],
            'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    }
}
