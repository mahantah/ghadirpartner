<?php
declare(strict_types=1);

/** Only a previously authenticated customer may enter the private PHP session store. */
final class PartnerNativeSession
{
    public static function native(): bool
    {
        return strpos($_SERVER['HTTP_USER_AGENT'] ?? '', 'GhadirPartnerNative/') === 0
            && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    public static function eligible(array $user): bool
    {
        return !empty($user['active']) && !empty($user['id']) && !empty($user['customer_id'])
            && ($user['roles'] ?? []) === ['customer'] && !empty($user['password_hash']);
    }

    public static function binding(array $user): string
    {
        return hash('sha256',serialize([(int)$user['id'],(int)$user['customer_id'],$user['password_hash']]));
    }

    public static function directory(): string
    {
        return dirname(__DIR__,2).'/gp-native-sessions';
    }

    /** Only resume an existing private file. Anonymous requests stay on normal PHP storage. */
    public static function prepare(string $directory): bool
    {
        $id=$_COOKIE[session_name()]??'';
        if (!self::native() || !is_string($id) || !preg_match('/^[A-Za-z0-9,-]{16,256}$/D',$id)
            || !is_file($directory.'/sess_'.$id)) return false;
        self::configure($directory);
        return true;
    }

    private static function configure(string $directory): void
    {
        if (session_module_name()!=='files' || session_save_path($directory)===false
            || ini_set('session.gc_probability','0')===false
            || ini_set('session.use_strict_mode','1')===false) {
            throw new RuntimeException('Private native session storage unavailable');
        }
    }

    public static function valid($user): bool
    {
        if (!isset($_SESSION['gp_native_binding'])) return true;
        return self::native() && is_array($user) && self::eligible($user)
            && hash_equals($_SESSION['gp_native_binding'],self::binding($user));
    }

    /** Called only after the normal active-user lookup succeeds. Rotate the ID on migration. */
    public static function persist(array $user,string $directory): void
    {
        if (!self::native() || !self::eligible($user) || isset($_SESSION['gp_native_binding'])
            || (int)($_SESSION['uid']??0)!==(int)$user['id']) return;
        if (!is_dir($directory) && !@mkdir($directory,0700) && !is_dir($directory)) {
            throw new RuntimeException('Native session directory unavailable');
        }
        if (!is_writable($directory) || is_link($directory) || session_module_name()!=='files') {
            throw new RuntimeException('Invalid native session directory');
        }
        $state=$_SESSION;
        if (!session_destroy()) throw new RuntimeException('Session migration failed');
        unset($_COOKIE[session_name()]);
        session_id('');
        self::configure($directory);
        if (!session_start()) throw new RuntimeException('Session start failed');
        $_SESSION=$state;
        $_SESSION['gp_native_binding']=self::binding($user);
    }
}
