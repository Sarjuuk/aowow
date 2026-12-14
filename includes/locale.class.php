<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


enum Locale : int
{                                                           // unused by    TC WoW self
    case EN =  0;                                           // enGB, enUS
    case KR =  1;                                           // koKR                 ?
    case FR =  2;                                           // frFR
    case DE =  3;                                           // deDE
    case CN =  4;                                           // zhCN, enCN
    case TW =  5;                                           // zhTW, enTW           x
    case ES =  6;                                           // esES
    case MX =  7;                                           // esMX                 x
    case RU =  8;                                           // ruRU
    case JP =  9;                                           // jaJP         x   x   x
    case PT = 10;                                           // ptPT, ptBR   x       ?
    case IT = 11;                                           // itIT         x   x   x

    private const int MASK_ALL = 0b000101011101;            // technically supported locales

    public function domain() : string                       // our subdomain / locale in web context
    {
        return match ($this)
        {
            self::EN => 'en',
            self::KR => 'ko',
            self::FR => 'fr',
            self::DE => 'de',
            self::CN => 'cn',
            self::TW => 'tw',
            self::ES => 'es',
            self::MX => 'mx',
            self::RU => 'ru',
            self::JP => 'jp',
            self::PT => 'pt',
            self::IT => 'it'
        };
    }

    public function json() : string                         // internal usage / json string
    {
        return match ($this)
        {
            self::EN => 'enus',
            self::KR => 'kokr',
            self::FR => 'frfr',
            self::DE => 'dede',
            self::CN => 'zhcn',
            self::TW => 'zhtw',
            self::ES => 'eses',
            self::MX => 'esmx',
            self::RU => 'ruru',
            self::JP => 'jajp',
            self::PT => 'ptpt',
            self::IT => 'itit'
        };
    }

    public function title() : string                        // localized language name
    {
        return match ($this)
        {
            self::EN => 'English',
            self::KR => '한국어',
            self::FR => 'Français',
            self::DE => 'Deutsch',
            self::CN => '简体中文',
            self::TW => '繁體中文',
            self::ES => 'Español',
            self::MX => 'Mexicano',
            self::RU => 'Русский',
            self::JP => '日本語',
            self::PT => 'Português',
            self::IT => 'Italiano'
        };
    }

    public function gameDirs() : array                      // setup data source / wow client locale code
    {
        return match ($this)
        {
            self::EN => ['enGB', 'enUS', ''],
            self::KR => ['koKR'],
            self::FR => ['frFR'],
            self::DE => ['deDE'],
            self::CN => ['zhCN', 'enCN'],
            self::TW => ['zhTW', 'enTW'],
            self::ES => ['esES'],
            self::MX => ['esMX'],
            self::RU => ['ruRU'],
            self::JP => ['jaJP'],
            self::PT => ['ptPT', 'ptBR'],
            self::IT => ['itIT']
        };
    }

    public function httpCode() : array                      // HTTP_ACCEPT_LANGUAGE
    {
        return match ($this)
        {
            self::EN => ['en-gb', 'en-au', 'en-bz', 'en-ca', 'en-ie', 'en-jm', 'en-nz', 'en-ph', 'en-za', 'en-tt', 'en-us', 'en-zw', 'en'],
            self::KR => ['ko-kr', 'ko-kp', 'ko'],
            self::FR => ['fr-fr', 'fr-be', 'fr-ca', 'fr-lu', 'fr-mc', 'fr-ch', 'fr'],
            self::DE => ['de-de', 'de-at', 'de-li', 'de-lu', 'de-ch', 'de'],
            self::CN => ['zh-cn', 'zh-hk', 'zh-sg', 'zh'],
            self::TW => ['zh-tw', 'tw'],
            self::ES => ['es-es', 'es-ar', 'es-bo', 'es-cl', 'es-co', 'es-cr', 'es-do', 'es-ec', 'es-sv', 'es-gt', 'es-hn', 'es-ni', 'es-pa', 'es-py', 'es-pe', 'es-pr', 'es-uy', 'es-ve', 'es'],
            self::MX => ['es-mx', 'mx'],
            self::RU => ['ru-ru', 'ru-mo', 'ru'],
            self::JP => ['ja-jp', 'ja'],
            self::PT => ['pt-br', 'pt'],
            self::IT => ['it-ch', 'it']
        };
    }

    public function hreflang(string $dash = '_') : string
    {
        return substr($this->httpCode()[0], 0, 2) . $dash . strtoupper(substr($this->httpCode()[0], -2));
    }

    public function isLogographic() : bool
    {
        return $this == Locale::CN || $this == Locale::TW || $this == Locale::KR;
    }

    public function validate() : ?self
    {
        return ($this->maskBit() & self::MASK_ALL & (Cfg::get('LOCALES') ?: 0xFFFF)) ? $this : null;
    }

    public function maskBit() : int
    {
        return (1 << $this->value);
    }

    public static function tryFromDomain(string $str) : ?self
    {
        foreach (self::cases() as $l)
            if ($l->validate() && $str == $l->domain())
                return $l;

        return null;
    }

    public static function tryFromHttpAcceptLanguage() : ?self
    {
        if (!($httpAccept = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))
            return null;

        $available = [];

        // e.g.: de,de-DE;q=0.9,en;q=0.8,en-GB;q=0.7,en-US;q=0.6
        foreach (explode(',', $httpAccept) as $loc)
        {
            if (!preg_match('/^\s*([a-z\-]+)(?:\s*;\s*q\s*=\s*([^\s,;]+))?\s*$/ui', $loc, $m, PREG_UNMATCHED_AS_NULL))
                continue;

            $q = $m[2] === null ? 1.0 : (is_numeric($m[2]) ? (float)$m[2] : -1.0);
            if ($q <= 0.0 || $q > 1.0)
                continue;

            $available[Util::lower($m[1])] = $q;
        }

        arsort($available, SORT_NUMERIC);                   // highest quality on top

        foreach ($available as $code => $_)
            foreach (self::cases() as $l)
                if ($l->validate() && in_array($code, $l->httpCode()))
                    return $l;

        return null;
    }

    public static function getFallback() : self
    {
        foreach (Locale::cases() as $l)
            if ($l->validate())
                return $l;

        // wow, you really fucked up your config mate!
        Log::error('there are no valid locales');
        return self::EN;
    }
}

?>
