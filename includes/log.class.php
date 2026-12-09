<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


final class Log
{
    private const int E_USER_BIT = 0x10000;

    public const int LEVEL_ALWAYS = 0;
    public const int LEVEL_ERROR  = 1;
    public const int LEVEL_WARN   = 2;
    public const int LEVEL_INFO   = 3;
    public const int LEVEL_OK     = 4;

    /** @var resource|null */
    private static         $logHandle = null;
    private static ?string $logFile   = null;


    /*****************/
    /* public logger */
    /*****************/

    public static function write(mixed ...$args) : void
    {
        self::log(self::LEVEL_ALWAYS, self::E_USER_BIT, self::formatMessage(...$args));
    }

    public static function success(mixed ...$args) : void
    {
        self::log(self::LEVEL_OK, self::E_USER_BIT, self::formatMessage(...$args));
    }

    public static function info(mixed ...$args) : void
    {
        $dbt = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
        if ($src = ($dbt['object'] ?? $dbt['class'] ?? '') . ($dbt['type'] ?? '') . ($dbt['function'] ?? ''))
            array_unshift($args, $src.' -');

        self::log(self::LEVEL_INFO, self::E_USER_BIT | E_NOTICE, self::formatMessage(...$args));
    }

    public static function warn(mixed ...$args) : void
    {
        $dbt = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
        if ($src = ($dbt['object'] ?? $dbt['class'] ?? '') . ($dbt['type'] ?? '') . ($dbt['function'] ?? ''))
            array_unshift($args, $src.' -');

        self::log(self::LEVEL_WARN, self::E_USER_BIT | E_WARNING, self::formatMessage(...$args), $dbt['file'], $dbt['line']);
    }

    public static function error(mixed ...$args) : void
    {
        $dbt = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
        if ($src = ($dbt['object'] ?? $dbt['class'] ?? '') . ($dbt['type'] ?? '') . ($dbt['function'] ?? ''))
            array_unshift($args, $src.' -');

        self::log(self::LEVEL_ERROR, self::E_USER_BIT | E_ERROR, self::formatMessage(...$args), $dbt['file'], $dbt['line']);
    }

    public static function exception(\Throwable $e) : void
    {
        self::log(self::LEVEL_ERROR, $e->getCode(), 'EXCEPTION - '.$e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
    }

    public static function diagnostic(int $errNo, string $errStr, string $errFile, int $errLine) : void
    {
        [$logLevel, $errName] = match($errNo)
        {
            E_PARSE,        E_COMPILE_ERROR,
            E_CORE_ERROR,   E_RECOVERABLE_ERROR,
            E_USER_ERROR,   E_ERROR              => [self::LEVEL_ERROR,  'ERROR'],
            E_USER_WARNING, E_WARNING            => [self::LEVEL_WARN,   'WARNING'],
            E_USER_NOTICE,  E_NOTICE             => [self::LEVEL_INFO,   'NOTICE'],
            default                              => [self::LEVEL_ALWAYS, 'UNKNOWN_ERROR']
        };

        self::log($logLevel, $errNo, $errName.' - '.$errStr, $errFile, $errLine);
    }


    /********************/
    /* log file handler */
    /********************/

    public static function openFile(string $file) : void
    {
        $file  = CLI::nicePath($file);
        $pInfo = pathinfo($file);

        $i = 0;
        while (file_exists($logFile = $pInfo['dirname'].'/'.$pInfo['filename'].($i ?: '').(isset($pInfo['extension']) ? '.'.$pInfo['extension'] : '')))
            $i++;

        self::$logHandle = fopen($logFile, 'w');
        self::$logFile   = $logFile;

        register_shutdown_function(self::closeFile(...));
    }

    public static function closeFile() : void
    {
        if (!self::$logHandle || ftell(self::$logHandle))
            return;

        // delete empty log files
        fclose(self::$logHandle);
        unlink(self::$logFile);
    }

    private static function log(int $lvl, int $errNo, string $msg, ?string $file = null, ?int $line = null, string $trace = '') : void
    {
        if (!$msg)
            return;

        // don't log non-error messages to db
        if ($file && $line !== null)
        {
            self::toDB($errNo, $msg, $file, $line);

            $msg .= ' @ '.$file. ':'.$line;
        }

        if ($trace)
            $msg .= PHP_EOL.$trace;

        self::toFile($msg, $lvl);

        if (CLI && class_exists(__NAMESPACE__.'\CLI'))
            CLI::write($msg, $lvl, noLog: true);
        else if (CLI)
            fwrite($lvl == self::LEVEL_ERROR ? STDERR : STDOUT, $msg.PHP_EOL);
        else if (Cfg::get('LOG_LEVEL') >= $lvl)
            Util::addNote($msg, U_GROUP_EMPLOYEE, $lvl);

        flush();
    }

    public static function toFile(string $msg, int $logLevel = self::LEVEL_ALWAYS) : void
    {
        if (!self::$logHandle)
            return;

        if (Cfg::get('LOG_LEVEL') >= $logLevel)
            fwrite(self::$logHandle, trim($msg).PHP_EOL);
    }

    private static function toDB(int $errNo, string $errStr, string $errFile, int $errLine) : void
    {
        if (!DB::isConnected(DB_AOWOW))
            return;

        if (!empty($_POST['password']))
            $_POST['password'] = '<removed>';
        if (!empty($_POST['c_password']))
            $_POST['c_password'] = '<removed>';

        $get  = CLI ? 'CLI' : substr($_SERVER['QUERY_STRING'] ?? '', 0, 250);
        $post = CLI ? Util::toString($_SERVER['argv'] ?? []) : http_build_query($_POST ?? []);

        DB::Aowow()->qry('INSERT INTO ::errors (`version`, `phpError`, `file`, `line`, `query`, `post`, `userGroups`, `message`) VALUES (%i, %i, %s, %i, %s, %s, %i, %s) ON DUPLICATE KEY UPDATE `occurences` = `occurences` + 1',
            AOWOW_REVISION, $errNo, $errFile, $errLine, $get, $post, User::$groups, $errStr
        );
    }

    private static function formatMessage(mixed ...$args) : string
    {
        return trim(array_reduce($args, fn($c, $x) => $c.' '.Util::toString($x)));
    }
}

?>
