<?php

declare(strict_types=1);

if(!defined('SECURE_ACCESS')) { die('Direct access not permitted'); }

require_once __DIR__ . '/download-files.php';
require_once __DIR__ . '/file-state.php';
require_once __DIR__ . '/comment-storage.php';

################################################
################################################
################################################

# require_once "SYSTEM/PHPLIB/htmlpurifier/library/HTMLPurifier.auto.php";

# require_once "SYSTEM/PHPLIB/simplehtmldom/simple_html_dom.php";

// require_once "SYSTEM/cred.php";

if(!is_file('SYSTEM/modules/null.txt') || !is_writable('SYSTEM/modules/null.txt')) {
    die("Файл SYSTEM/modules/null.txt не существует или недоступен для записи. Проверьте права доступа и владельца файла.");
}

if(!is_file('SYSTEM/modules/dummy.txt') || !is_writable('SYSTEM/modules/dummy.txt')) {
    die("Файл SYSTEM/modules/dummy.txt не существует или недоступен для записи. Проверьте права доступа и владельца файла.");
}

$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
$userAgent = substr($userAgent, 0, 512);

$ip = $_SERVER['REMOTE_ADDR'] ?? "0.0.0.0";

// Дополнительно можно добавить валидацию IP
if(!filter_var($ip, FILTER_VALIDATE_IP)) {
    $ip = "0.0.0.0"; // Неизвестный IP
}

$url = sprintf(
    "%s://%s%s",
    isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off' ? 'https' : 'http',
    $_SERVER['SERVER_NAME'] ?? 'localhost',
    explode("?", safeRequestUri($_SERVER['REQUEST_URI'] ?? '/'))[0]
);

if(isset($_SESSION["username"]) && isset($_SESSION["userhash"])) {
    $username = $_SESSION["username"];
    $userhash = $_SESSION["userhash"];

    if(array_key_exists($username, $cred)) {
        $credParts = explode("<!!!>", $cred[$username], 2);
    }

    if(array_key_exists($username, $cred) && isset($credParts[1]) && hash_equals($userhash, hash('sha512', $credParts[1].$ip.$userAgent))) {
        $checkpermission = (int)$credParts[0];
    } else {
        $checkpermission = 0;
    }
} else {
    $checkpermission = 0;
}



/**
 * Обновляет mtime файла или снимка и атомарно сохраняет версию в файле .time.
 *
 * @param string $file Путь к целевому файлу
 * @param float|null $customTime Версия вместо текущего времени
 * @param string|null $stagedFile Снимок, который будет опубликован под блокировкой .wait
 * @return bool true, если mtime обновлён и метка полностью записана
 */
function touchMy(string $file, ?float $customTime = null, ?string $stagedFile = null): bool {
    $timeToWrite = $customTime ?? microtime(true);

    if(!is_finite($timeToWrite) || $timeToWrite < PHP_INT_MIN || $timeToWrite >= PHP_INT_MAX) {
        return false;
    }

    $contents = sprintf('%.4F', $timeToWrite);
    $target = $stagedFile ?? $file;

    clearstatcache();
    if(!is_file($target) || !@touch($target, (int)(float)$contents)) {
        return false;
    }

    return replaceFileContents($file . '.time', $contents);
}

/**
 * Возвращает большую из меток filemtime() и ПУТЬ_К_ФАЙЛУ.time с точностью %.4F.
 * Если .time отсутствует, недоступен или повреждён — использует filemtime().
 * Если mtime целевого файла недоступен (в том числе файл удалён) — возвращает 0.0.
 * Результат остаётся float; завершающие нули нужны только при выводе через sprintf().
 */
function filemtimeMy(string $file): float {
    global $waitFile;

    clearstatcache();
    if(!is_file($file)) {
        return 0.0;
    }

    $waitPath = $file . '.wait';
    $alreadyLocked = is_resource($waitFile) && stream_get_meta_data($waitFile)['uri'] === $waitPath;
    $reader = $alreadyLocked ? false : (lockStateFile($waitPath, LOCK_SH) ?: lockStateFile($waitPath, LOCK_SH, 'rb'));

    try {
        // Писатель успевает сохранить версию и заменить снимок до снятия .wait.
        clearstatcache();
        $fileTime = @filemtime($file);
        if($fileTime === false) {
            return 0.0;
        }

        $time = (float)$fileTime;
        $contents = @file_get_contents($file . '.time', false, null, 0, 64);
        if($contents !== false && strlen($contents) < 64) {
            $contents = trim($contents);
            if(is_numeric($contents) && is_finite((float)$contents)) {
                $time = max($time, (float)$contents);
            }
        }

        return (float)sprintf('%.4F', $time);
    } finally {
        if($reader !== false) {
            fclose($reader);
        }
    }
}

# DO NOT DELETE
$chTimeDB = filemtimeMy("DATABASE/DB/data.html");

class SafeSplFileObject extends SplFileObject {

    protected function getContext(): string {
        return $this->getRealPath() ?: 'неизвестный файл';
    }

    public function fwriteOrDie(string $data): void {

        $context = $this->getContext();

        $written = $this->fwrite($data);
        if($written === false || $written < strlen($data)) {
            die("fwriteOrDie: ошибка записи в поток ($context)");
        }
    }

    public function freadOrDie(int $length): string|false {

        $context = $this->getContext();

        if($length <= 0) {
            die("freadOrDie: недопустимая длина $length ($context)");
        }

        if($this->eof()) {
            return false;
        }

        $data = $this->fread($length);

        if($data === false) {
            die("freadOrDie: ошибка чтения из потока ($context)");
        }

        // Конец файла, обнаруженный непосредственно при чтении
        if($data === '' && $this->eof()) {
            return false;
        }

        return $data;
    }

    // Безопасное чтение строки.
    // false — только при EOF.
    // Ошибка чтения — PANIC.
    public function fgetsOrDie(): string|false {

        if($this->eof()) {
            return false;
        }

        $context = $this->getContext();

        try {
            $line = $this->fgets();

            if($line === '' && $this->eof()) {
                return false;
            }

            return $line;

        } catch(RuntimeException $e) {
            die("fgetsOrDie: ошибка чтения строки ($context): " . $e->getMessage());
        }
    }

    public function seekOrDie(int $line): void {

        $context = $this->getContext();

        if($line < 0) {

            unlockByName($_SESSION['username'] ?? 'dummy');

            die("seekOrDie: отрицательный номер строки $line ($context)");
        }

        $this->seek($line);

        // Проверяем позицию, НЕ считывая содержимое строки
        if(
            !$this->valid() ||
            $this->key() !== $line // ||
            // $this->getSize() === 0
        ) {

            unlockByName($_SESSION['username'] ?? 'dummy');

            die("seekOrDie: строка $line выходит за пределы файла ($context)");
        }
    }

    public function fflushOrDie(): void {

        if(!$this->fflush()) {
            $context = $this->getContext();

            die("fflushOrDie: ошибка сброса буфера ($context)");
        }
    }
}

function openFileOrDie(string $filename, string $mode = 'r'): SafeSplFileObject {
    try {
        return new SafeSplFileObject($filename, $mode);
    } catch (Throwable $e) {
        die("Ошибка при открытии файла '$filename': " . $e->getMessage() . ", проверьте права доступа к файлам и их владельца.");
    }
}

function fopenOrDie(string $filename, string $mode = 'r') {
    $handle = fopen($filename, $mode);
    if($handle === false) {
        die("Не удалось открыть файл: $filename, проверьте права доступа к файлам и их владельца.");
    }
    return $handle;
}

/**
 * @param resource $file
 * @return array{id:string, start:int, end:int, line:string, seo:string}|null
 */
function findPageRecord($file, string $pageId, int $offset): ?array {
    if(preg_match('/\A[a-f0-9]{40}\z/', $pageId) !== 1) {
        return null;
    }

    $match = static function (int $start, string $line) use ($pageId): ?array {
        if(!str_starts_with($line, $pageId . '<head')
            || preg_match('#\A[a-f0-9]{40}<head([1-6])>(.+?)</head\1>(\d+)<!1!>(\d+)<!2!>#u',
                mb_substr($line, 0, 300), $parts) !== 1) {
            return null;
        }

        return ['id' => $pageId, 'start' => $start, 'end' => $start + strlen($line), 'line' => $line, 'seo' => $parts[3]];
    };

    // Смещение из меню можно использовать только на границе записи.
    if($offset >= 0 && ($offset === 0 || (@fseek($file, $offset - 1) === 0 && @fread($file, 1) === "\n"))
        && @fseek($file, $offset) === 0) {
        $line = fgetsOrDie($file);
        if($line !== false && ($record = $match($offset, $line)) !== null) {
            return $record;
        }
    }

    if(@rewind($file)) {
        $start = 0;
        while(($line = fgetsOrDie($file)) !== false) {
            $record = $match($start, $line);
            if($record !== null) {
                return $record;
            }
            $start += strlen($line);
        }
    }

    return null;
}

function readPageRecord(string $pageId, int $offset): string|false {
    $file = @fopen('DATABASE/DB/data.html', 'rb');
    if($file === false) {
        return false;
    }

    try {
        $record = findPageRecord($file, $pageId, $offset);
        return $record === null ? false : substr($record['line'], 40);
    } finally {
        fclose($file);
    }
}

function pageInSnapshot($file, int $index): ?array {
    global $idcache, $pgaddrcache, $query;

    return findPageRecord($file, $idcache[$index] ?? '', $query[$pgaddrcache[$index] ?? ''] ?? -1);
}

function getFileOrDie(string $filename): string {
    $content = file_get_contents($filename);
    if($content === false) {
        die("Не удалось прочитать файл: $filename, проверьте права доступа к файлам и их владельца.");
    }
    return $content;
}

function putFileOrDie(string $filename, string $data, int $flags = 0): int {
    $result = file_put_contents($filename, $data, $flags);
    if($result !== strlen($data)) {
        die("Не удалось записать в файл: $filename, проверьте права доступа к файлам и их владельца.");
    }
    return $result;
}

function fwriteOrDie($handle, string $data) {

    $meta = stream_get_meta_data($handle);
    $context = $meta['uri'] ?? 'unknown stream'; // /path/to/file.txt

    $written = fwrite($handle, $data);
    if($written === false || $written < strlen($data)) {
        die("fwriteOrDie: ошибка записи в поток ($context)");
    }
}

function freadOrDie($handle, int $length): string|false {

    $meta = stream_get_meta_data($handle);
    $context = $meta['uri'] ?? 'unknown stream'; // /path/to/file.txt

    if(feof($handle)) {
        return false;
    }

    $data = fread($handle, $length);
    if($data === false) {
        die("freadOrDie: ошибка чтения данных из потока ($context)");
    }

    return $data;
}

function fgetsOrDie($handle): string|false {

    $meta = stream_get_meta_data($handle);
    $context = $meta['uri'] ?? 'unknown stream'; // /path/to/file.txt

    if(feof($handle)) {
        return false;
    }

    $line = fgets($handle);
    if($line === false && !feof($handle)) {
        die("fgetsOrDie: ошибка чтения строки из потока ($context)");
    }

    return $line;
}

function ftruncateOrDie($handle, int $size) {

    $meta = stream_get_meta_data($handle);
    $context = $meta['uri'] ?? 'unknown stream'; // /path/to/file.txt

    if(!ftruncate($handle, $size)) {
        die("ftruncateOrDie: ошибка усечения файла ($context)");
    }
}

function fseekOrDie($handle, int $offset, int $whence = SEEK_SET): void {
    
    $meta = stream_get_meta_data($handle);
    $context = $meta['uri'] ?? 'unknown stream';

    if(fseek($handle, $offset, $whence) !== 0) {
        die("fseekOrDie: ошибка смещения курсора ($context, offset: $offset)");
    }
}

function fflushOrDie($handle): void {

    if(!is_resource($handle) || get_resource_type($handle) !== 'stream') {
        die('fflushOrDie: недопустимый файловый дескриптор');
    }

    if(!fflush($handle)) {
        die('fflushOrDie: ошибка сброса буфера в файл');
    }
}



function set_cookie(string $name, string $value, int $expires): bool
{
    return setcookie($name, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}




/*
 * Вызывать после normalize_entities_my().
 * Заменён только шаг 1 исходной mb_superTrim(). Шаги 2–4 сохранены.
 *
 * Явный WhiteList печатных именованных сущностей HTML 4.01.
 * Источник: https://www.w3.org/TR/html401/sgml/entities.html
 * Из 252 имён исключены 7 пробельных/форматирующих:
 * nbsp, ensp, emsp, thinsp, zwnj, lrm, rlm.
 *
 * Числовые записи: только кодовые точки разрешённых HTML4-знаков
 * и печатный ASCII (33–126), перечисленные в массиве буквально.
 * Прочие записи, включая сущности смайликов, удаляются.
 * HTML5-имена не разрешены: например, &heartsuit; и &apos;.
 * Апостроф допустим как &#39; или как настоящий символ Unicode/ASCII.
 * Настоящие Unicode-эмодзи обрабатываются исходными шагами 2–4.
 */
function mb_superTrim(string $text): string {

    // 1. WhiteList: разрешено только то, что явно перечислено.
    static $whiteList = [

        // Печатные именованные сущности HTML 4.01. Регистр значим.
        '&Aacute;' => true, '&aacute;' => true, '&Acirc;' => true, '&acirc;' => true, '&acute;' => true,
        '&AElig;' => true, '&aelig;' => true, '&Agrave;' => true, '&agrave;' => true, '&alefsym;' => true,
        '&Alpha;' => true, '&alpha;' => true, '&amp;' => true, '&and;' => true, '&ang;' => true,
        '&Aring;' => true, '&aring;' => true, '&asymp;' => true, '&Atilde;' => true, '&atilde;' => true,
        '&Auml;' => true, '&auml;' => true, '&bdquo;' => true, '&Beta;' => true, '&beta;' => true,
        '&brvbar;' => true, '&bull;' => true, '&cap;' => true, '&Ccedil;' => true, '&ccedil;' => true,
        '&cedil;' => true, '&cent;' => true, '&Chi;' => true, '&chi;' => true, '&circ;' => true,
        '&clubs;' => true, '&cong;' => true, '&copy;' => true, '&crarr;' => true, '&cup;' => true,
        '&curren;' => true, '&Dagger;' => true, '&dagger;' => true, '&dArr;' => true, '&darr;' => true,
        '&deg;' => true, '&Delta;' => true, '&delta;' => true, '&diams;' => true, '&divide;' => true,
        '&Eacute;' => true, '&eacute;' => true, '&Ecirc;' => true, '&ecirc;' => true, '&Egrave;' => true,
        '&egrave;' => true, '&empty;' => true, '&Epsilon;' => true, '&epsilon;' => true, '&equiv;' => true,
        '&Eta;' => true, '&eta;' => true, '&ETH;' => true, '&eth;' => true, '&Euml;' => true, '&euml;' => true,
        '&euro;' => true, '&exist;' => true, '&fnof;' => true, '&forall;' => true, '&frac12;' => true,
        '&frac14;' => true, '&frac34;' => true, '&frasl;' => true, '&Gamma;' => true, '&gamma;' => true,
        '&ge;' => true, '&gt;' => true, '&hArr;' => true, '&harr;' => true, '&hearts;' => true,
        '&hellip;' => true, '&Iacute;' => true, '&iacute;' => true, '&Icirc;' => true, '&icirc;' => true,
        '&iexcl;' => true, '&Igrave;' => true, '&igrave;' => true, '&image;' => true, '&infin;' => true,
        '&int;' => true, '&Iota;' => true, '&iota;' => true, '&iquest;' => true, '&isin;' => true,
        '&Iuml;' => true, '&iuml;' => true, '&Kappa;' => true, '&kappa;' => true, '&Lambda;' => true,
        '&lambda;' => true, '&lang;' => true, '&laquo;' => true, '&lArr;' => true, '&larr;' => true,
        '&lceil;' => true, '&ldquo;' => true, '&le;' => true, '&lfloor;' => true, '&lowast;' => true,
        '&loz;' => true, '&lsaquo;' => true, '&lsquo;' => true, '&lt;' => true, '&macr;' => true,
        '&mdash;' => true, '&micro;' => true, '&middot;' => true, '&minus;' => true, '&Mu;' => true,
        '&mu;' => true, '&nabla;' => true, '&ndash;' => true, '&ne;' => true, '&ni;' => true, '&not;' => true,
        '&notin;' => true, '&nsub;' => true, '&Ntilde;' => true, '&ntilde;' => true, '&Nu;' => true,
        '&nu;' => true, '&Oacute;' => true, '&oacute;' => true, '&Ocirc;' => true, '&ocirc;' => true,
        '&OElig;' => true, '&oelig;' => true, '&Ograve;' => true, '&ograve;' => true, '&oline;' => true,
        '&Omega;' => true, '&omega;' => true, '&Omicron;' => true, '&omicron;' => true, '&oplus;' => true,
        '&or;' => true, '&ordf;' => true, '&ordm;' => true, '&Oslash;' => true, '&oslash;' => true,
        '&Otilde;' => true, '&otilde;' => true, '&otimes;' => true, '&Ouml;' => true, '&ouml;' => true,
        '&para;' => true, '&part;' => true, '&permil;' => true, '&perp;' => true, '&Phi;' => true,
        '&phi;' => true, '&Pi;' => true, '&pi;' => true, '&piv;' => true, '&plusmn;' => true,
        '&pound;' => true, '&Prime;' => true, '&prime;' => true, '&prod;' => true, '&prop;' => true,
        '&Psi;' => true, '&psi;' => true, '&quot;' => true, '&radic;' => true, '&rang;' => true,
        '&raquo;' => true, '&rArr;' => true, '&rarr;' => true, '&rceil;' => true, '&rdquo;' => true,
        '&real;' => true, '&reg;' => true, '&rfloor;' => true, '&Rho;' => true, '&rho;' => true,
        '&rsaquo;' => true, '&rsquo;' => true, '&sbquo;' => true, '&Scaron;' => true, '&scaron;' => true,
        '&sdot;' => true, '&sect;' => true, '&Sigma;' => true, '&sigma;' => true, '&sigmaf;' => true,
        '&sim;' => true, '&spades;' => true, '&sub;' => true, '&sube;' => true, '&sum;' => true,
        '&sup1;' => true, '&sup2;' => true, '&sup3;' => true, '&sup;' => true, '&supe;' => true,
        '&szlig;' => true, '&Tau;' => true, '&tau;' => true, '&there4;' => true, '&Theta;' => true,
        '&theta;' => true, '&thetasym;' => true, '&THORN;' => true, '&thorn;' => true, '&tilde;' => true,
        '&times;' => true, '&trade;' => true, '&Uacute;' => true, '&uacute;' => true, '&uArr;' => true,
        '&uarr;' => true, '&Ucirc;' => true, '&ucirc;' => true, '&Ugrave;' => true, '&ugrave;' => true,
        '&uml;' => true, '&upsih;' => true, '&Upsilon;' => true, '&upsilon;' => true, '&Uuml;' => true,
        '&uuml;' => true, '&weierp;' => true, '&Xi;' => true, '&xi;' => true, '&Yacute;' => true,
        '&yacute;' => true, '&yen;' => true, '&Yuml;' => true, '&yuml;' => true, '&Zeta;' => true,
        '&zeta;' => true, '&zwj;' => true, '&shy;' => true,

        // Десятичные записи этих же символов и печатного ASCII.
        '&#33;' => true, '&#34;' => true, '&#35;' => true, '&#36;' => true, '&#37;' => true, '&#38;' => true,
        '&#39;' => true, '&#40;' => true, '&#41;' => true, '&#42;' => true, '&#43;' => true, '&#44;' => true,
        '&#45;' => true, '&#46;' => true, '&#47;' => true, '&#48;' => true, '&#49;' => true, '&#50;' => true,
        '&#51;' => true, '&#52;' => true, '&#53;' => true, '&#54;' => true, '&#55;' => true, '&#56;' => true,
        '&#57;' => true, '&#58;' => true, '&#59;' => true, '&#60;' => true, '&#61;' => true, '&#62;' => true,
        '&#63;' => true, '&#64;' => true, '&#65;' => true, '&#66;' => true, '&#67;' => true, '&#68;' => true,
        '&#69;' => true, '&#70;' => true, '&#71;' => true, '&#72;' => true, '&#73;' => true, '&#74;' => true,
        '&#75;' => true, '&#76;' => true, '&#77;' => true, '&#78;' => true, '&#79;' => true, '&#80;' => true,
        '&#81;' => true, '&#82;' => true, '&#83;' => true, '&#84;' => true, '&#85;' => true, '&#86;' => true,
        '&#87;' => true, '&#88;' => true, '&#89;' => true, '&#90;' => true, '&#91;' => true, '&#92;' => true,
        '&#93;' => true, '&#94;' => true, '&#95;' => true, '&#96;' => true, '&#97;' => true, '&#98;' => true,
        '&#99;' => true, '&#100;' => true, '&#101;' => true, '&#102;' => true, '&#103;' => true,
        '&#104;' => true, '&#105;' => true, '&#106;' => true, '&#107;' => true, '&#108;' => true,
        '&#109;' => true, '&#110;' => true, '&#111;' => true, '&#112;' => true, '&#113;' => true,
        '&#114;' => true, '&#115;' => true, '&#116;' => true, '&#117;' => true, '&#118;' => true,
        '&#119;' => true, '&#120;' => true, '&#121;' => true, '&#122;' => true, '&#123;' => true,
        '&#124;' => true, '&#125;' => true, '&#126;' => true, '&#161;' => true, '&#162;' => true,
        '&#163;' => true, '&#164;' => true, '&#165;' => true, '&#166;' => true, '&#167;' => true,
        '&#168;' => true, '&#169;' => true, '&#170;' => true, '&#171;' => true, '&#172;' => true,
        '&#174;' => true, '&#175;' => true, '&#176;' => true, '&#177;' => true, '&#178;' => true,
        '&#179;' => true, '&#180;' => true, '&#181;' => true, '&#182;' => true, '&#183;' => true,
        '&#184;' => true, '&#185;' => true, '&#186;' => true, '&#187;' => true, '&#188;' => true,
        '&#189;' => true, '&#190;' => true, '&#191;' => true, '&#192;' => true, '&#193;' => true,
        '&#194;' => true, '&#195;' => true, '&#196;' => true, '&#197;' => true, '&#198;' => true,
        '&#199;' => true, '&#200;' => true, '&#201;' => true, '&#202;' => true, '&#203;' => true,
        '&#204;' => true, '&#205;' => true, '&#206;' => true, '&#207;' => true, '&#208;' => true,
        '&#209;' => true, '&#210;' => true, '&#211;' => true, '&#212;' => true, '&#213;' => true,
        '&#214;' => true, '&#215;' => true, '&#216;' => true, '&#217;' => true, '&#218;' => true,
        '&#219;' => true, '&#220;' => true, '&#221;' => true, '&#222;' => true, '&#223;' => true,
        '&#224;' => true, '&#225;' => true, '&#226;' => true, '&#227;' => true, '&#228;' => true,
        '&#229;' => true, '&#230;' => true, '&#231;' => true, '&#232;' => true, '&#233;' => true,
        '&#234;' => true, '&#235;' => true, '&#236;' => true, '&#237;' => true, '&#238;' => true,
        '&#239;' => true, '&#240;' => true, '&#241;' => true, '&#242;' => true, '&#243;' => true,
        '&#244;' => true, '&#245;' => true, '&#246;' => true, '&#247;' => true, '&#248;' => true,
        '&#249;' => true, '&#250;' => true, '&#251;' => true, '&#252;' => true, '&#253;' => true,
        '&#254;' => true, '&#255;' => true, '&#338;' => true, '&#339;' => true, '&#352;' => true,
        '&#353;' => true, '&#376;' => true, '&#402;' => true, '&#710;' => true, '&#732;' => true,
        '&#913;' => true, '&#914;' => true, '&#915;' => true, '&#916;' => true, '&#917;' => true,
        '&#918;' => true, '&#919;' => true, '&#920;' => true, '&#921;' => true, '&#922;' => true,
        '&#923;' => true, '&#924;' => true, '&#925;' => true, '&#926;' => true, '&#927;' => true,
        '&#928;' => true, '&#929;' => true, '&#931;' => true, '&#932;' => true, '&#933;' => true,
        '&#934;' => true, '&#935;' => true, '&#936;' => true, '&#937;' => true, '&#945;' => true,
        '&#946;' => true, '&#947;' => true, '&#948;' => true, '&#949;' => true, '&#950;' => true,
        '&#951;' => true, '&#952;' => true, '&#953;' => true, '&#954;' => true, '&#955;' => true,
        '&#956;' => true, '&#957;' => true, '&#958;' => true, '&#959;' => true, '&#960;' => true,
        '&#961;' => true, '&#962;' => true, '&#963;' => true, '&#964;' => true, '&#965;' => true,
        '&#966;' => true, '&#967;' => true, '&#968;' => true, '&#969;' => true, '&#977;' => true,
        '&#978;' => true, '&#982;' => true, '&#8211;' => true, '&#8212;' => true, '&#8216;' => true,
        '&#8217;' => true, '&#8218;' => true, '&#8220;' => true, '&#8221;' => true, '&#8222;' => true,
        '&#8224;' => true, '&#8225;' => true, '&#8226;' => true, '&#8230;' => true, '&#8240;' => true,
        '&#8242;' => true, '&#8243;' => true, '&#8249;' => true, '&#8250;' => true, '&#8254;' => true,
        '&#8260;' => true, '&#8364;' => true, '&#8465;' => true, '&#8472;' => true, '&#8476;' => true,
        '&#8482;' => true, '&#8501;' => true, '&#8592;' => true, '&#8593;' => true, '&#8594;' => true,
        '&#8595;' => true, '&#8596;' => true, '&#8629;' => true, '&#8656;' => true, '&#8657;' => true,
        '&#8658;' => true, '&#8659;' => true, '&#8660;' => true, '&#8704;' => true, '&#8706;' => true,
        '&#8707;' => true, '&#8709;' => true, '&#8711;' => true, '&#8712;' => true, '&#8713;' => true,
        '&#8715;' => true, '&#8719;' => true, '&#8721;' => true, '&#8722;' => true, '&#8727;' => true,
        '&#8730;' => true, '&#8733;' => true, '&#8734;' => true, '&#8736;' => true, '&#8743;' => true,
        '&#8744;' => true, '&#8745;' => true, '&#8746;' => true, '&#8747;' => true, '&#8756;' => true,
        '&#8764;' => true, '&#8773;' => true, '&#8776;' => true, '&#8800;' => true, '&#8801;' => true,
        '&#8804;' => true, '&#8805;' => true, '&#8834;' => true, '&#8835;' => true, '&#8836;' => true,
        '&#8838;' => true, '&#8839;' => true, '&#8853;' => true, '&#8855;' => true, '&#8869;' => true,
        '&#8901;' => true, '&#8968;' => true, '&#8969;' => true, '&#8970;' => true, '&#8971;' => true,
        '&#9001;' => true, '&#9002;' => true, '&#9674;' => true, '&#9824;' => true, '&#9827;' => true,
        '&#9829;' => true, '&#9830;' => true, '&#8205;' => true, '&#173;' => true,
    ];

    $text = preg_replace_callback(
        '/&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);/i',
        static function ($m) use ($whiteList) {
            return isset($whiteList[$m[0]]) ? $m[0] : '';
        },
        $text
    );

    // 2. Удаляем управляющие и форматирующие символы,
    // сохраняя ZWJ, мягкий перенос и составные emoji-флаги.

    $text = preg_replace_callback(
        '/(\x{1F3F4}[\x{E0030}-\x{E0039}\x{E0061}-\x{E007A}]+\x{E007F})|[\p{Cc}\p{Cf}]/u',
        static function ($m) {

            $ch = $m[0];

            // Сохраняем полную последовательность emoji-флага
            if(isset($m[1]) && $m[1] !== '') {
                return $m[1];
            }

            // Сохраняем ZWJ
            if($ch === "\u{200D}") {
                return $ch;
            }

            // Сохраняем мягкий перенос
            if($ch === "\u{00AD}") {
                return $ch;
            }

            // Удаляем CR
            if($ch === "\r") {
                return '';
            }

            // Остальные управляющие и форматирующие
            // символы заменяем пробелом
            return ' ';

        },
        $text
    );

    // 3. Удаляем Unicode-пробелы по краям
    $text = preg_replace('/^[\p{Z}]+|[\p{Z}]+$/u', '', $text);

    // 4. Нормализуем все пробельные символы внутри
    return preg_replace('/[\p{Z}]+/u', ' ', $text);
}




/*
 * Вызывать после normalize_entities_my().
 * Заменён только шаг 1 исходной mb_superTrim(). Шаги 2–4 сохранены.
 *
 * Явный WhiteList печатных именованных сущностей HTML 4.01.
 * Источник: https://www.w3.org/TR/html401/sgml/entities.html
 * Из 252 имён исключены 6 пробельных/форматирующих:
 * ensp, emsp, thinsp, zwnj, lrm, rlm.
 *
 * Числовые записи: только кодовые точки разрешённых HTML4-знаков
 * и печатный ASCII (33–126), перечисленные в массиве буквально.
 * Прочие записи, включая сущности смайликов, удаляются.
 * HTML5-имена не разрешены: например, &heartsuit; и &apos;.
 * Апостроф допустим как &#39; или как настоящий символ Unicode/ASCII.
 * Настоящие Unicode-эмодзи обрабатываются исходными шагами 2–4.
 */
function mb_softTrim(string $text): string {
    
    // Удаляем управляющие и форматирующие символы,
    // но сохраняем LF, ZWJ, мягкий перенос и emoji-флаги.

    $text = preg_replace_callback(
        '/(\x{1F3F4}[\x{E0030}-\x{E0039}\x{E0061}-\x{E007A}]+\x{E007F})|[\p{Cc}\p{Cf}]/u',
        static function($m) {

            $ch = $m[0];

            // Сохраняем составные emoji-флаги
            if(isset($m[1]) && $m[1] !== '') {
                return $m[1];
            }

            // Сохраняем LF
            if($ch === "\n") {
                return $ch;
            }

            // Удаляем CR
            if($ch === "\r") {
                return '';
            }

            // Сохраняем мягкий перенос
            if($ch === "\u{00AD}") {
                return $ch;
            }

            // Сохраняем ZWJ
            if($ch === "\u{200D}") {
                return $ch;
            }

            // Остальные управляющие и форматирующие
            // символы заменяем пробелом
            return ' ';

        },
        $text
    );
    

    // WhiteList: разрешено только то, что явно перечислено.
    static $whiteList = [

        // Печатные именованные сущности HTML 4.01. Регистр значим.
        '&Aacute;' => true, '&aacute;' => true, '&Acirc;' => true, '&acirc;' => true, '&acute;' => true,
        '&AElig;' => true, '&aelig;' => true, '&Agrave;' => true, '&agrave;' => true, '&alefsym;' => true,
        '&Alpha;' => true, '&alpha;' => true, '&amp;' => true, '&and;' => true, '&ang;' => true,
        '&Aring;' => true, '&aring;' => true, '&asymp;' => true, '&Atilde;' => true, '&atilde;' => true,
        '&Auml;' => true, '&auml;' => true, '&bdquo;' => true, '&Beta;' => true, '&beta;' => true,
        '&brvbar;' => true, '&bull;' => true, '&cap;' => true, '&Ccedil;' => true, '&ccedil;' => true,
        '&cedil;' => true, '&cent;' => true, '&Chi;' => true, '&chi;' => true, '&circ;' => true,
        '&clubs;' => true, '&cong;' => true, '&copy;' => true, '&crarr;' => true, '&cup;' => true,
        '&curren;' => true, '&Dagger;' => true, '&dagger;' => true, '&dArr;' => true, '&darr;' => true,
        '&deg;' => true, '&Delta;' => true, '&delta;' => true, '&diams;' => true, '&divide;' => true,
        '&Eacute;' => true, '&eacute;' => true, '&Ecirc;' => true, '&ecirc;' => true, '&Egrave;' => true,
        '&egrave;' => true, '&empty;' => true, '&Epsilon;' => true, '&epsilon;' => true, '&equiv;' => true,
        '&Eta;' => true, '&eta;' => true, '&ETH;' => true, '&eth;' => true, '&Euml;' => true, '&euml;' => true,
        '&euro;' => true, '&exist;' => true, '&fnof;' => true, '&forall;' => true, '&frac12;' => true,
        '&frac14;' => true, '&frac34;' => true, '&frasl;' => true, '&Gamma;' => true, '&gamma;' => true,
        '&ge;' => true, '&gt;' => true, '&hArr;' => true, '&harr;' => true, '&hearts;' => true,
        '&hellip;' => true, '&Iacute;' => true, '&iacute;' => true, '&Icirc;' => true, '&icirc;' => true,
        '&iexcl;' => true, '&Igrave;' => true, '&igrave;' => true, '&image;' => true, '&infin;' => true,
        '&int;' => true, '&Iota;' => true, '&iota;' => true, '&iquest;' => true, '&isin;' => true,
        '&Iuml;' => true, '&iuml;' => true, '&Kappa;' => true, '&kappa;' => true, '&Lambda;' => true,
        '&lambda;' => true, '&lang;' => true, '&laquo;' => true, '&lArr;' => true, '&larr;' => true,
        '&lceil;' => true, '&ldquo;' => true, '&le;' => true, '&lfloor;' => true, '&lowast;' => true,
        '&loz;' => true, '&lsaquo;' => true, '&lsquo;' => true, '&lt;' => true, '&macr;' => true,
        '&mdash;' => true, '&micro;' => true, '&middot;' => true, '&minus;' => true, '&Mu;' => true,
        '&mu;' => true, '&nabla;' => true, '&ndash;' => true, '&ne;' => true, '&ni;' => true, '&not;' => true,
        '&notin;' => true, '&nsub;' => true, '&Ntilde;' => true, '&ntilde;' => true, '&Nu;' => true,
        '&nu;' => true, '&Oacute;' => true, '&oacute;' => true, '&Ocirc;' => true, '&ocirc;' => true,
        '&OElig;' => true, '&oelig;' => true, '&Ograve;' => true, '&ograve;' => true, '&oline;' => true,
        '&Omega;' => true, '&omega;' => true, '&Omicron;' => true, '&omicron;' => true, '&oplus;' => true,
        '&or;' => true, '&ordf;' => true, '&ordm;' => true, '&Oslash;' => true, '&oslash;' => true,
        '&Otilde;' => true, '&otilde;' => true, '&otimes;' => true, '&Ouml;' => true, '&ouml;' => true,
        '&para;' => true, '&part;' => true, '&permil;' => true, '&perp;' => true, '&Phi;' => true,
        '&phi;' => true, '&Pi;' => true, '&pi;' => true, '&piv;' => true, '&plusmn;' => true,
        '&pound;' => true, '&Prime;' => true, '&prime;' => true, '&prod;' => true, '&prop;' => true,
        '&Psi;' => true, '&psi;' => true, '&quot;' => true, '&radic;' => true, '&rang;' => true,
        '&raquo;' => true, '&rArr;' => true, '&rarr;' => true, '&rceil;' => true, '&rdquo;' => true,
        '&real;' => true, '&reg;' => true, '&rfloor;' => true, '&Rho;' => true, '&rho;' => true,
        '&rsaquo;' => true, '&rsquo;' => true, '&sbquo;' => true, '&Scaron;' => true, '&scaron;' => true,
        '&sdot;' => true, '&sect;' => true, '&Sigma;' => true, '&sigma;' => true, '&sigmaf;' => true,
        '&sim;' => true, '&spades;' => true, '&sub;' => true, '&sube;' => true, '&sum;' => true,
        '&sup1;' => true, '&sup2;' => true, '&sup3;' => true, '&sup;' => true, '&supe;' => true,
        '&szlig;' => true, '&Tau;' => true, '&tau;' => true, '&there4;' => true, '&Theta;' => true,
        '&theta;' => true, '&thetasym;' => true, '&THORN;' => true, '&thorn;' => true, '&tilde;' => true,
        '&times;' => true, '&trade;' => true, '&Uacute;' => true, '&uacute;' => true, '&uArr;' => true,
        '&uarr;' => true, '&Ucirc;' => true, '&ucirc;' => true, '&Ugrave;' => true, '&ugrave;' => true,
        '&uml;' => true, '&upsih;' => true, '&Upsilon;' => true, '&upsilon;' => true, '&Uuml;' => true,
        '&uuml;' => true, '&weierp;' => true, '&Xi;' => true, '&xi;' => true, '&Yacute;' => true,
        '&yacute;' => true, '&yen;' => true, '&Yuml;' => true, '&yuml;' => true, '&Zeta;' => true,
        '&zeta;' => true, '&nbsp;' => true, '&zwj;' => true, '&shy;' => true,

        // Десятичные записи этих же символов и печатного ASCII.
        '&#33;' => true, '&#34;' => true, '&#35;' => true, '&#36;' => true, '&#37;' => true, '&#38;' => true,
        '&#39;' => true, '&#40;' => true, '&#41;' => true, '&#42;' => true, '&#43;' => true, '&#44;' => true,
        '&#45;' => true, '&#46;' => true, '&#47;' => true, '&#48;' => true, '&#49;' => true, '&#50;' => true,
        '&#51;' => true, '&#52;' => true, '&#53;' => true, '&#54;' => true, '&#55;' => true, '&#56;' => true,
        '&#57;' => true, '&#58;' => true, '&#59;' => true, '&#60;' => true, '&#61;' => true, '&#62;' => true,
        '&#63;' => true, '&#64;' => true, '&#65;' => true, '&#66;' => true, '&#67;' => true, '&#68;' => true,
        '&#69;' => true, '&#70;' => true, '&#71;' => true, '&#72;' => true, '&#73;' => true, '&#74;' => true,
        '&#75;' => true, '&#76;' => true, '&#77;' => true, '&#78;' => true, '&#79;' => true, '&#80;' => true,
        '&#81;' => true, '&#82;' => true, '&#83;' => true, '&#84;' => true, '&#85;' => true, '&#86;' => true,
        '&#87;' => true, '&#88;' => true, '&#89;' => true, '&#90;' => true, '&#91;' => true, '&#92;' => true,
        '&#93;' => true, '&#94;' => true, '&#95;' => true, '&#96;' => true, '&#97;' => true, '&#98;' => true,
        '&#99;' => true, '&#100;' => true, '&#101;' => true, '&#102;' => true, '&#103;' => true,
        '&#104;' => true, '&#105;' => true, '&#106;' => true, '&#107;' => true, '&#108;' => true,
        '&#109;' => true, '&#110;' => true, '&#111;' => true, '&#112;' => true, '&#113;' => true,
        '&#114;' => true, '&#115;' => true, '&#116;' => true, '&#117;' => true, '&#118;' => true,
        '&#119;' => true, '&#120;' => true, '&#121;' => true, '&#122;' => true, '&#123;' => true,
        '&#124;' => true, '&#125;' => true, '&#126;' => true, '&#161;' => true, '&#162;' => true,
        '&#163;' => true, '&#164;' => true, '&#165;' => true, '&#166;' => true, '&#167;' => true,
        '&#168;' => true, '&#169;' => true, '&#170;' => true, '&#171;' => true, '&#172;' => true,
        '&#174;' => true, '&#175;' => true, '&#176;' => true, '&#177;' => true, '&#178;' => true,
        '&#179;' => true, '&#180;' => true, '&#181;' => true, '&#182;' => true, '&#183;' => true,
        '&#184;' => true, '&#185;' => true, '&#186;' => true, '&#187;' => true, '&#188;' => true,
        '&#189;' => true, '&#190;' => true, '&#191;' => true, '&#192;' => true, '&#193;' => true,
        '&#194;' => true, '&#195;' => true, '&#196;' => true, '&#197;' => true, '&#198;' => true,
        '&#199;' => true, '&#200;' => true, '&#201;' => true, '&#202;' => true, '&#203;' => true,
        '&#204;' => true, '&#205;' => true, '&#206;' => true, '&#207;' => true, '&#208;' => true,
        '&#209;' => true, '&#210;' => true, '&#211;' => true, '&#212;' => true, '&#213;' => true,
        '&#214;' => true, '&#215;' => true, '&#216;' => true, '&#217;' => true, '&#218;' => true,
        '&#219;' => true, '&#220;' => true, '&#221;' => true, '&#222;' => true, '&#223;' => true,
        '&#224;' => true, '&#225;' => true, '&#226;' => true, '&#227;' => true, '&#228;' => true,
        '&#229;' => true, '&#230;' => true, '&#231;' => true, '&#232;' => true, '&#233;' => true,
        '&#234;' => true, '&#235;' => true, '&#236;' => true, '&#237;' => true, '&#238;' => true,
        '&#239;' => true, '&#240;' => true, '&#241;' => true, '&#242;' => true, '&#243;' => true,
        '&#244;' => true, '&#245;' => true, '&#246;' => true, '&#247;' => true, '&#248;' => true,
        '&#249;' => true, '&#250;' => true, '&#251;' => true, '&#252;' => true, '&#253;' => true,
        '&#254;' => true, '&#255;' => true, '&#338;' => true, '&#339;' => true, '&#352;' => true,
        '&#353;' => true, '&#376;' => true, '&#402;' => true, '&#710;' => true, '&#732;' => true,
        '&#913;' => true, '&#914;' => true, '&#915;' => true, '&#916;' => true, '&#917;' => true,
        '&#918;' => true, '&#919;' => true, '&#920;' => true, '&#921;' => true, '&#922;' => true,
        '&#923;' => true, '&#924;' => true, '&#925;' => true, '&#926;' => true, '&#927;' => true,
        '&#928;' => true, '&#929;' => true, '&#931;' => true, '&#932;' => true, '&#933;' => true,
        '&#934;' => true, '&#935;' => true, '&#936;' => true, '&#937;' => true, '&#945;' => true,
        '&#946;' => true, '&#947;' => true, '&#948;' => true, '&#949;' => true, '&#950;' => true,
        '&#951;' => true, '&#952;' => true, '&#953;' => true, '&#954;' => true, '&#955;' => true,
        '&#956;' => true, '&#957;' => true, '&#958;' => true, '&#959;' => true, '&#960;' => true,
        '&#961;' => true, '&#962;' => true, '&#963;' => true, '&#964;' => true, '&#965;' => true,
        '&#966;' => true, '&#967;' => true, '&#968;' => true, '&#969;' => true, '&#977;' => true,
        '&#978;' => true, '&#982;' => true, '&#8211;' => true, '&#8212;' => true, '&#8216;' => true,
        '&#8217;' => true, '&#8218;' => true, '&#8220;' => true, '&#8221;' => true, '&#8222;' => true,
        '&#8224;' => true, '&#8225;' => true, '&#8226;' => true, '&#8230;' => true, '&#8240;' => true,
        '&#8242;' => true, '&#8243;' => true, '&#8249;' => true, '&#8250;' => true, '&#8254;' => true,
        '&#8260;' => true, '&#8364;' => true, '&#8465;' => true, '&#8472;' => true, '&#8476;' => true,
        '&#8482;' => true, '&#8501;' => true, '&#8592;' => true, '&#8593;' => true, '&#8594;' => true,
        '&#8595;' => true, '&#8596;' => true, '&#8629;' => true, '&#8656;' => true, '&#8657;' => true,
        '&#8658;' => true, '&#8659;' => true, '&#8660;' => true, '&#8704;' => true, '&#8706;' => true,
        '&#8707;' => true, '&#8709;' => true, '&#8711;' => true, '&#8712;' => true, '&#8713;' => true,
        '&#8715;' => true, '&#8719;' => true, '&#8721;' => true, '&#8722;' => true, '&#8727;' => true,
        '&#8730;' => true, '&#8733;' => true, '&#8734;' => true, '&#8736;' => true, '&#8743;' => true,
        '&#8744;' => true, '&#8745;' => true, '&#8746;' => true, '&#8747;' => true, '&#8756;' => true,
        '&#8764;' => true, '&#8773;' => true, '&#8776;' => true, '&#8800;' => true, '&#8801;' => true,
        '&#8804;' => true, '&#8805;' => true, '&#8834;' => true, '&#8835;' => true, '&#8836;' => true,
        '&#8838;' => true, '&#8839;' => true, '&#8853;' => true, '&#8855;' => true, '&#8869;' => true,
        '&#8901;' => true, '&#8968;' => true, '&#8969;' => true, '&#8970;' => true, '&#8971;' => true,
        '&#9001;' => true, '&#9002;' => true, '&#9674;' => true, '&#9824;' => true, '&#9827;' => true,
        '&#9829;' => true, '&#9830;' => true, '&#160;' => true, '&#8205;' => true, '&#173;' => true,
    ];

    $text = preg_replace_callback(
        '/&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);/i',
        static function ($m) use ($whiteList) {
            return isset($whiteList[$m[0]]) ? $m[0] : '';
        },
        $text
    );

    
    // Удаляем все пробельные и "невидимые" символы по краям, включая все Unicode-переносы
    $text = preg_replace('/^(?:\p{Z}|\R)+|(?:\p{Z}|\R)+$/u', '', $text);

    return $text;
}

// Регулярное выражение для замены шаблона {{youtube|ID|width}}
$patternYT = '/\{\{youtube\|([a-zA-Z0-9_-]+)(?:\|(\d+))?\}\}/';
$replacementYT = static function ($matches) {

    global $sMobile;

    $videoId = $matches[1] ?? "";

    // Задаем ширину iframe, если она указана, иначе по умолчанию 100%
    $width = (int)($matches[2] ?? 0);

    // Если ширина задана
    if($width > 32 && $width < 66 && $sMobile !== "-mobile") {
        return "<div class='vid-wrapper' style='width: {$width}%; float: right; clear: right;'><iframe src='https://www.youtube.com/embed/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    } else {
        // Если ширина не в процентах, возвращаем адаптивный вариант
        return "<div class='vid-wrapper' style='clear: both;'><iframe src='https://www.youtube.com/embed/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    }
};

// Регулярное выражение для замены шаблона {{vimeo|ID|width}}
$patternVimeo = '/\{\{vimeo\|([0-9]+)(?:\|(\d+))?\}\}/'; // ID в Vimeo всегда числовое
$replacementVimeo = static function ($matches) {

    global $sMobile;

    $videoId = $matches[1] ?? "";

    // Задаем ширину iframe, если она указана, иначе по умолчанию 100%
    $width = (int)($matches[2] ?? 0);

    // Если ширина задана
    if($width > 32 && $width < 66 && $sMobile !== "-mobile") {
        return "<div class='vid-wrapper' style='width: {$width}%; float: right; clear: right;'><iframe src='https://player.vimeo.com/video/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    } else {
        // Если ширина не в процентах, возвращаем адаптивный вариант
        return "<div class='vid-wrapper' style='clear: both;'><iframe src='https://player.vimeo.com/video/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    }
};

// Регулярное выражение для замены шаблона {{dailymotion|ID|width}}
$patternDM = '/\{\{dailymotion\|([a-zA-Z0-9]+)(?:\|(\d+))?\}\}/';
$replacementDM = static function ($matches) {

    global $sMobile;

    $videoId = $matches[1] ?? "";

    // Задаем ширину iframe, если она указана, иначе по умолчанию 100%
    $width = (int)($matches[2] ?? 0);

    // Если ширина задана
    if($width > 32 && $width < 66 && $sMobile !== "-mobile") {
        return "<div class='vid-wrapper' style='width: {$width}%; float: right; clear: right;'><iframe src='https://www.dailymotion.com/embed/video/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    } else {
        // Если ширина не в процентах, возвращаем адаптивный вариант
        return "<div class='vid-wrapper' style='clear: both;'><iframe src='https://www.dailymotion.com/embed/video/$videoId' class='vid-iframe' allowfullscreen='allowfullscreen' title='Видео. Возможно музыка или, например, конференция.' loading='lazy'></iframe></div>";
    }
};

// {{download|FILE}}
$patternDLCNT = '/\{\{download\|([^\}\r\n]+?)\}\}/u';
$replacementDLCNT = static function ($m) {
    static $downloadNumber = 0;

    $raw = trim($m[1] ?? '');
    $file = basename(str_replace('\\', '/', $raw));
    if(!isDownloadFilename($file) || !is_file("DATABASE/fupload/$file")) {
        // Кнопка в списке файлов копирует имя в URL-кодировке.
        $decoded = rawurldecode($file);
        $file = $decoded !== $file && isDownloadFilename($decoded) && is_file("DATABASE/fupload/$decoded")
            ? $decoded
            : filter_filename($raw, failOnInvalid: false);
    }

    if (!isDownloadFilename($file)) {
        return "<div style='background:#F00; color:#FFF; font-size: 3rem;'>ERR: bad file</div>";
    }

    $pathFile = "DATABASE/fupload/$file";
    if (is_file($pathFile) && !is_link($pathFile)) {

        $dlSize = ((int)@filesize($pathFile)) / 1024;

        $dlSize = round($dlSize, 2);

        $dlcntFmt = number_format(readDownloadCount($file), 0, ',', ' ');

        $targetIframe = htmlPrepID($file) . '-' . ++$downloadNumber;

        $safeName = htmlspecialchars($file, ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE, 'UTF-8');

        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        $inlineExt = [
        'adoc'       => 1,
        'ass'        => 1,
        'bib'        => 1,
        'cfg'        => 1,
        'conf'       => 1,
        'csv'        => 1,
        'diff'       => 1,
        'ini'        => 1,
        'json'       => 1,
        'log'        => 1,
        'md'         => 1,
        'nfo'        => 1,
        'org'        => 1,
        'patch'      => 1,
        'pdf'        => 1,
        'properties' => 1,
        'rst'        => 1,
        'srt'        => 1,
        'ssa'        => 1,
        'sub'        => 1,
        'tex'        => 1,
        'toml'       => 1,
        'tsv'        => 1,
        'txt'        => 1,
        'vtt'        => 1,
        'xml'        => 1,
        'yaml'       => 1,
        'yml'        => 1,
        ];

        $href = 'SYSTEM/modules/download.php?file=' . rawurlencode($file);
        $dlTable = "<table class='dl-tpl'><tbody>
        <tr><td colspan='2'>";
        
        if(isset($inlineExt[$ext])) {

            $dlTable .= "<a href=\"{$href}\" onclick=\"DlIncrement('DLINC-$targetIframe')\" target='_blank' download='{$safeName}'>Скачать <strong>{$safeName}</strong></a>";

        } else {

            $dlTable .= "<a href=\"{$href}\" onclick=\"DlIncrement('DLINC-$targetIframe')\" target='auxFrame-$targetIframe' download='{$safeName}'>Скачать <strong>{$safeName}</strong></a>";
        }
        
        $dlTable .= "</td></tr>

        <tr><td class='a3'>Размер на диске: </td><td class='a4'>{$dlSize} КиБ</td></tr>

        <tr><td class='a3'>Всего загрузок: </td><td class='a4'><span id='DLINC-$targetIframe'>{$dlcntFmt}</span><iframe name='auxFrame-$targetIframe' src='about:blank' width='15' height='15' style='background: transparent'></iframe></td></tr>

        </tbody></table>";

        return $dlTable;
    } else {

        return "<div style='background:#F00; color:#FFF; font-size: 3rem;'>ERR: File 404</div>";
    }
};

// Применение:
// $html = preg_replace_callback($patternDLCNT, $replacementDLCNT, $html);

function generateSalt($username, $password) {
    // Генерируем битовую маску соли на основе хэша имени пользователя
    $saltMask = hex2bin(hash('sha256', $username));
    $saltMask = shuffleString($saltMask, sha512FoldXor($password));
    // Генерируем исходный хэш пароля
    $passwordHash = hex2bin(hash('sha512', $password));
    $passwordHash = shuffleString($passwordHash, sha512FoldXor($password));
    // Искажаем хэш пароля с помощью XOR и соли
    $result = '';
    for ($i = 0; $i < strlen($passwordHash); $i++) {
        $result .= $passwordHash[$i] ^ $saltMask[$i % strlen($saltMask)];
    }
    // Преобразуем результат обратно в HEX и возвращаем
    return bin2hex($result);
}

/**
 * @param array      $array
 * @param int|string $position
 * @param mixed      $insert
 */
function array_insert_m(&$array, $position, $insert) {
    if(is_int($position)) {
        array_splice($array, $position, 0, $insert);
    } else {
        $pos   = (int)array_search($position, array_keys($array), true);
        $array = array_merge(
            array_slice($array, 0, $pos),
            $insert,
            array_slice($array, $pos)
        );
    }
}

function filterUsername(string $username): bool {

    // Невалидный UTF-8
    if(!mb_check_encoding($username, 'UTF-8')) {
        return false;
    }

    $lenghtCheck = $username;

    $username = normalize_entities_my($username);

    // Пустое имя или имя, состоящее только из пробельных символов
    if($username === '' || preg_match('/^[\p{Z}\s]*$/u', $username)) {
        return false;
    }

    // Управляющие символы:
    // NUL, TAB, CR, LF, DEL, C1 controls и т. д.
    if(preg_match('/\p{Cc}/u', $username)) {
        return false;
    }

    // Unicode-переводы строк, которые не входят в \p{Cc}
    // U+2028 LINE SEPARATOR
    // U+2029 PARAGRAPH SEPARATOR
    if(preg_match('/[\x{2028}\x{2029}]/u', $username)) {
        return false;
    }

    if(str_contains($username, '\\')) {
        return false;
    }

    $normalizedUsername = mb_superTrim($username);

    $usernameDec = html_entity_decode($normalizedUsername, ENT_QUOTES | ENT_HTML401, 'UTF-8');

    if(preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $usernameDec) !== 1) {
        return false;
    }

    if(mb_strlen($usernameDec) < 3 || mb_strlen($lenghtCheck) > 50) {
        return false;
    }

    return ($username === $normalizedUsername);

    /// return true;
}

function validateVisitorName(mixed $value, array $credentials, bool $truncate = false): ?string {
    if(!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        return null;
    }

    $visitor = htmlspecialchars($value, ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE, 'UTF-8', false);
    if($truncate) {
        $visitor = mb_substr($visitor, 0, 50);
        // Убираем остаток HTML-сущности, если обрезка пришлась на её середину.
        $visitor = preg_replace('/&[^;]*\z/', '', $visitor) ?? '';
    }

    return filterUsername($visitor) && !array_key_exists($visitor, $credentials) ? $visitor : null;
}

/**
 * Запоминает хеш CAPTCHA среди последних 32 значений для текущего IP.
 * true — новый хеш сохранён; false — хеш уже использован.
 * Ошибки чтения, структуры данных и записи вызывают исключение.
 */
function repeatCaptcha(string $userInput): bool {
    global $ip;

    $sessionDir = 'DATABASE/comments/capt/';
    $sessionFile = $sessionDir . sha1($ip) . '.json';
    $maxEntries = 32;
    $lock = lockStateFile($sessionFile . '.lock', LOCK_EX);
    if($lock === false) {
        throw new RuntimeException('Не удалось заблокировать историю CAPTCHA.');
    }

    try {
        clearstatcache(true, $sessionFile);
        $json = file_exists($sessionFile) ? @file_get_contents($sessionFile) : '';
        if($json === false) {
            throw new RuntimeException('Не удалось прочитать историю CAPTCHA.');
        }

        // Новый файл пуст. Непустой файл обязан содержать корректную историю.
        $sessionData = $json === ''
            ? ['captchas' => []]
            : json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if(!is_array($sessionData) || !isset($sessionData['captchas']) || !is_array($sessionData['captchas']) || !array_is_list($sessionData['captchas'])) {
            throw new RuntimeException('Некорректная структура истории CAPTCHA.');
        }

        foreach($sessionData['captchas'] as $hash) {
            if(!is_string($hash)) {
                throw new RuntimeException('Некорректное значение в истории CAPTCHA.');
            }
        }

        if(in_array($userInput, $sessionData['captchas'], true)) {
            return false;
        }

        $sessionData['captchas'][] = $userInput;
        $sessionData['captchas'] = array_slice($sessionData['captchas'], -$maxEntries);
        $json = json_encode($sessionData, JSON_THROW_ON_ERROR);

        if(!replaceFileContents($sessionFile, $json)) {
            throw new RuntimeException('Не удалось полностью сохранить историю CAPTCHA.');
        }

        return true;
    } finally {
        fclose($lock);
    }
}

/**
 * Разрешает один вызов на IP раз в 180 секунд и сохраняет его время.
 * Отказ не обновляет временную метку.
 * Ошибки чтения, структуры данных и записи вызывают исключение.
 */
function canProceed(string $datip): bool {
    $lockDir = 'DATABASE/comments/lock/';
    $stateFile = $lockDir . sha1($datip) . '.json';
    $interval = 180;
    $lock = lockStateFile($stateFile . '.lock', LOCK_EX);
    if($lock === false) {
        throw new RuntimeException('Не удалось заблокировать временную метку комментария.');
    }

    try {
        clearstatcache(true, $stateFile);
        $json = file_exists($stateFile) ? @file_get_contents($stateFile) : '';
        if($json === false) {
            throw new RuntimeException('Не удалось прочитать временную метку комментария.');
        }

        $now = time();

        // Новый файл пуст. Непустой файл обязан содержать корректную метку.
        if($json !== '') {
            $lockData = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            if(!is_array($lockData) || !isset($lockData['last_call']) || !is_int($lockData['last_call']) || $lockData['last_call'] < 0) {
                throw new RuntimeException('Некорректная временная метка комментария.');
            }

            if(($now - $lockData['last_call']) < $interval) {
                return false;
            }
        }

        $json = json_encode(['last_call' => $now], JSON_THROW_ON_ERROR);

        if(!replaceFileContents($stateFile, $json)) {
            throw new RuntimeException('Не удалось полностью сохранить временную метку комментария.');
        }

        return true;
    } finally {
        fclose($lock);
    }
}



function refreshhandle($time, $link, $update = true) {

    global $head;

    if($update) {
        refreshCaches();
        unlockByName($_SESSION['username'] ?? 'dummy');
    }

    $time = (int)$time;

    // Проверяем адрес до HTML- и JavaScript-экранирования.
    $link = safeRequestUri($link);

    /*
    if(!mb_check_encoding($link, 'UTF-8')) {
        die('PANIC: Broken Redirect URL Encoding!');
    }
    */

    $linkHtml = htmlspecialchars(
        $link,
        ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE,
        'UTF-8',
        true
    );

    $linkJs = json_encode(
        $link,
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_THROW_ON_ERROR
    );

    if($time > 0) {

        $head .= "

            <noscript>
                <meta http-equiv='refresh' content='{$time};url={$linkHtml}' />
            </noscript>

            <script>
                window.addEventListener('DOMContentLoaded', function() {

                    setTimeout(function() {
                        window.location.replace({$linkJs});
                    }, {$time} * 1000);
                });
            </script>\n\n";

    } else {

        exit(
            "<!DOCTYPE html>
            <html>
                <head>
                    <meta charset='UTF-8' />

                    <noscript>
                        <meta http-equiv='refresh' content='0;url={$linkHtml}' />
                    </noscript>

                    <script>
                        window.location.replace({$linkJs});
                    </script>
                </head>

                <body>&nbsp;</body>
            </html>\n"
        );
    }
}



function dbprepApnd($filename, ?float $expectedVersion = null, ?callable $beforeCopy = null, ?int &$failureStatus = null): bool {

    global $waitFile;

    if(function_exists('ignore_user_abort')) {

        ignore_user_abort(true); // Установить игнорирование разрыва соединения
    }

    $failureStatus = 500;
    $waitFile = lockStateFile($filename . '.wait', LOCK_EX);
    if($waitFile === false) {
        return false;
    }

    if($expectedVersion !== null && filemtimeMy($filename) !== $expectedVersion) {
        $failureStatus = 409;
        fclose($waitFile);
        return false;
    }

    if($beforeCopy !== null) {
        try {
            $canCopy = $beforeCopy();
        } catch(Throwable $e) {
            fclose($waitFile);
            throw $e;
        }
        if(!$canCopy) {
            $failureStatus = 404;
            fclose($waitFile);
            return false;
        }
    }

    $pid = (string)getmypid();
    $lockFile = $filename . '.lock';
    $newFile = $filename . '.new.' . $pid;
    $newFileSrc = $filename . '.src.' . $pid;

    // Источник и приёмник должны содержать байты одной и той же версии.
    if(@file_put_contents($lockFile, $pid, LOCK_EX) !== strlen($pid)
        || !@copy($filename, $newFile) || !@copy($newFile, $newFileSrc)) {
        cancelDatabaseWrite($filename);
        return false;
    }

    $failureStatus = null;
    return true;
}

function preparePageWrite(): bool {
    global $chTimeDB;

    if(dbprepApnd('DATABASE/DB/data.html', $chTimeDB, failureStatus: $failureStatus)) {
        return true;
    }

    return reportPageWriteFailure($failureStatus);
}

function reportPageWriteFailure(int $status = 409): bool {
    global $errmsg;

    http_response_code($status);
    $message = $status === 409
        ? 'Страницы были изменены. Обновите страницу и повторите действие.'
        : 'Не удалось сохранить изменения страниц.';
    $errmsg = "<h1>ОШИБКА.</h1><p class='big'>$message</p>";
    unlockByName($_SESSION['username'] ?? 'dummy');
    return false;
}

/** Заменяет диапазон байтов в подготовленной копии базы, пока удерживается .wait. */
function rewritePageSnapshot($source, int $start, int $end, callable $writeReplacement): bool {
    $stat = @fstat($source);
    if($stat === false || $start < 0 || $end < $start || $end > $stat['size']) {
        return false;
    }

    $targetPath = 'DATABASE/DB/data.html.new.' . getmypid();
    $target = @fopen($targetPath, 'r+b');
    if($target === false) {
        return false;
    }

    $hasTail = $end < $stat['size'];
    $useConcater = $hasTail && catTailAvailable();
    try {
        $written = @ftruncate($target, $start)
            && @fseek($target, $start) === 0
            && $writeReplacement($target)
            && (!$hasTail || $useConcater || (@fseek($source, $end) === 0
                && @stream_copy_to_stream($source, $target) === $stat['size'] - $end))
            && @fflush($target);
    } finally {
        fclose($target);
    }

    return $written && (!$useConcater
        || concater($targetPath, stream_get_meta_data($source)['uri'], $end, failOnError: false));
}

function cancelDatabaseWrite(string $filename): void {
    global $waitFile;

    @unlink($filename . '.new.' . getmypid());
    @unlink($filename . '.src.' . getmypid());
    fclose($waitFile);
}

function dbprepCache(string $filename): bool {

    global $waitFile;

    if(function_exists('ignore_user_abort')) {

        ignore_user_abort(true); // Установить игнорирование разрыва соединения
    }

    $waitFile = lockStateFile($filename . '.wait', LOCK_EX);
    if($waitFile === false) {
        return false;
    }

    $pid = (string)getmypid();
    if(@file_put_contents($filename . '.lock', $pid, LOCK_EX) !== strlen($pid)) {
        fclose($waitFile);
        return false;
    }

    return true;
}

function writeNavigationCache(string $filename, string $data, ?float $version = null): bool {
    if(!dbprepCache($filename)) {
        return false;
    }

    $staged = $filename . '.new.' . getmypid();
    if(@file_put_contents($staged, $data) !== strlen($data)) {
        cancelDatabaseWrite($filename);
        return false;
    }

    return dbdone($filename, '', version: $version, reportFailure: false);
}

function dbdone($filename, $recovery, ?callable $beforeUnlock = null, ?float $version = null, bool $reportFailure = true) {

    global $waitFile;

    $locktmp = lockStateFile($filename . '.lock', LOCK_SH, 'rb');
    $pid = (string)getmypid();
    $owner = '';
    $published = false;
    try {
        if($locktmp !== false) {
            $owner = trim((string)@stream_get_contents($locktmp), " \t\r\n");
            if($owner === $pid) {
                $staged = $filename . '.new.' . $pid;
                $version ??= max(microtime(true), filemtimeMy($filename) + 0.0001);
                // Сначала сохраняем версию. При сбое прежняя база остаётся целой.
                $published = touchMy($filename, $version, $staged) && @rename($staged, $filename);
            }
            fclose($locktmp);
        }

        if($published && $beforeUnlock !== null) {
            $beforeUnlock();
        }
    } finally {
        if(is_resource($locktmp)) {
            fclose($locktmp);
        }
        if($published) {
            @unlink($filename . '.src.' . $pid);
            fclose($waitFile);
        } else {
            cancelDatabaseWrite($filename);
        }
    }

    if($published || !$reportFailure) {
        return $published;
    }

    $status = ctype_digit($owner) && $owner !== $pid ? 409 : 500;
    return reportDatabaseWriteFailure($recovery, $status);
}

function reportDatabaseWriteFailure($recovery, int $status = 500): bool {
    global $errmsg, $content, $safeGet, $safePost;

    if(!isset($safePost['commpost']) && !isset($safeGet['cmove'])) {
        unlockByName($_SESSION['username'] ?? 'dummy');
    }

    http_response_code($status);
    $message = $status === 409
        ? 'База данных была изменена внешним процессом.'
        : 'Не удалось сохранить изменения. Проверьте права доступа и свободное место на диске.';
    $errmsg = "<h1>RECOVERY.</h1><p class='big'><strong>$message</strong></p>";
    $recovery = (string)$recovery;
    $recovery = htmlspecialchars($recovery === '' ? 'ДАННЫЕ НЕ СОХРАНЕНЫ!' : $recovery, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $content = "<textarea style='width: 95%; min-height: 65vh; padding: 2%; resize: none;' readonly='readonly'>".$recovery."</textarea>";
    return false;
}

function mylog($line) {

    $datetime = new DateTime();
    $mydate = $datetime->format('Y-m-d H:i:s');
    $record = $mydate.": ".$line."<br />\n";
    if(@file_put_contents("DATABASE/DB/sys.log", $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
        error_log('Froggy-BLC: ' . trim(strip_tags($record)));
    }
}

function stripFirstLine($text) {
    return substr($text, strpos($text, "\n") + 1);
}

function rusTranslitHelper($st) {
    $st = strtr($st, array(
        'а' => 'a', 'б' => 'b', 'в' => 'v',
        'г' => 'g', 'д' => 'd', 'е' => 'e',
        'ё' => 'yo', 'ж' => 'zh', 'з' => 'z',
        'и' => 'i', 'й' => 'j', 'к' => 'k',
        'л' => 'l', 'м' => 'm', 'н' => 'n',
        'о' => 'o', 'п' => 'p', 'р' => 'r',
        'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c',
        'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch',
        'ь' => '', 'ы' => 'y', 'ъ' => '-',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya',

        'А' => 'A', 'Б' => 'B', 'В' => 'V',
        'Г' => 'G', 'Д' => 'D', 'Е' => 'E',
        'Ё' => 'Yo', 'Ж' => 'Zh', 'З' => 'Z',
        'И' => 'I', 'Й' => 'J', 'К' => 'K',
        'Л' => 'L', 'М' => 'M', 'Н' => 'N',
        'О' => 'O', 'П' => 'P', 'Р' => 'R',
        'С' => 'S', 'Т' => 'T', 'У' => 'U',
        'Ф' => 'F', 'Х' => 'H', 'Ц' => 'C',
        'Ч' => 'Ch', 'Ш' => 'Sh', 'Щ' => 'Sch',
        'Ь' => '', 'Ы' => 'Y', 'Ъ' => '-',
        'Э' => 'E', 'Ю' => 'Yu', 'Я' => 'Ya',
    ));
    return $st;
}


/*
function urlPrep($st) {

    $st = ltrim($st, '?');

    $st = normalize_entities_my($st);

    $st = mb_superTrim($st);
    
    $st = strtr($st, [

        // Валюты (популярные и редкие)
        '¤' => '.currency.',   // универсальный символ валюты
        '£' => '.pound.',      // британский фунт
        '¥' => '.yen.',        // японская и китайская валюта
        '€' => '.euro.',       // евро
        '₹' => '.inr.',        // индийская рупия
        '₨' => '.rp.',        // рупия (универсальная)
        '₩' => '.won.',        // южнокорейская вона
        '₪' => '.ils.',        // израильский шекель
        '₡' => '.crc.',        // коста-риканский колон
        '₢' => '.cruzeiro.',   // бразильский крузейро (устар.)
        '₣' => '.franc.',      // французский франк
        '₤' => '.lira.',       // итальянская лира
        '₥' => '.mill.',       // милль (1/1000 доллара)
        '₦' => '.ngn.',        // найра (Нигерия)
        '₧' => '.peseta.',     // песета (Испания, устар.)
        '₫' => '.vnd.',        // донг (Вьетнам)
        '₭' => '.kip.',        // кип (Лаос)
        '₮' => '.tugrik.',     // тугрик (Монголия)
        '₯' => '.drachma.',    // драхма (Греция, устар.)
        '₰' => '.pfennig.',    // пфенниг (Германия, истор.)
        '₱' => '.peso.',       // песо (Филиппины)
        '₲' => '.pyg.',        // гуарани (Парагвай)
        '₳' => '.austral.',    // аустраль (Аргентина, устар.)
        '₴' => '.uah.',        // гривна (Украина)
        '₵' => '.cedi.',       // седи (Гана)
        '₶' => '.livre.',      // ливр (Франция, истор.)
        '₷' => '.spesmilo.',  // спесмило (эсперанто)
        '₸' => '.tenge.',      // тенге (Казахстан)
        '₺' => '.try.',        // турецкая лира
        '฿' => '.thb.',        // бат (Таиланд)
        '₽' => '.rub.',        // российский рубль
        '₿' => '.btc.',        // биткоин
        '$' => '.doll.',       // доллар
    
        // Единицы измерения
        '′' => '.prime.',
        '″' => '.dprime.',
        'µ' => '.micro.',
        'Ω' => '.ohm.',
        '‰' => '.permil.',
        '‱' => '.permyriad.',
        '℉' => '.fah.',
        '℃' => '.cels.',
        'ℓ' => '.liter.',
        '℮' => '.estimated.',
        '㎏' => '.kg.',
        '㎜' => '.mm.',
        '㎝' => '.cm.',
        '㎞' => '.km.',
        '㎡' => '.m2.',
        '㎖' => '.ml.',
        '㎍' => '.mcg.',
        '㏄' => '.cc.',
    
        '@' => '.at.',          // Удаляется
        '%' => '.proc.',        // Удаляется
        '°' => '.deg.',         // Удаляется
        '{' => '.lfig.',        // Удаляется
        '}' => '.rfig.',        // Удаляется
        '=' => '.eq.',          // Удаляется
        '[' => '.lbrac.',       // Удаляется
        ']' => '.rbrac.',       // Удаляется
        '№' => '.Num.',          // Удаляется
        '|' => '.I.',           // Удаляется
        '\\' => '.bsl.',        // Удаляется
        ':' => '.col.',         // Удаляется
        '?' => '.qst.',         // Удаляется
        '*' => '.star.',        // Удаляется
    
        // Дополнительные, которых нет в whitelist
        '^' => '.pow.',
        /* '~' => '.tilde.', * / // оставлен только если ты захочешь удалять его
        '`' => '.bqt.',
        '¬' => '.not.',
        '©' => '.copy.',
        '®' => '.reg.',
        '™' => '.tm.',
        '§' => '.sect.',
        '×' => '.mult.',
        '÷' => '.div.',
        '‽' => '.interrobang.',
        '…' => '.dots.',
        '–' => '.ndash.',
        '—' => '.mdash.',
        '•' => '.bullet.',
        '«' => '.lq.',
        '»' => '.rq.'

    ]);
    

    /// $st = emojiToHtmlEntities($st);

    $st = strtr($st, [
        '&laquo;'=> '.lq.',
        '&raquo;'=> '.rq.',
     /* '\''     => '.apos.',
        '&#039;' => '.apos.', * /
        '&#39;'  => '-',
     /* '&#x27;' => '.apos.', * /
        '&#'     => '.',         // Обработка всех &#123; сущностей
     /* '"'      => '.quot.',
        '<'      => '.lt.',
        '>'      => '.gt.',
        '&lt;'   => '.lt.',
        '&gt;'   => '.gt.',
        '&quot;' => '.quot.', * /
        '&amp;'  => '.n.',
        '#' => '.sharp.',
     /* '&'      => '.',
        ';'      => '.',          
        ';.' => ';' * /

        '&'      => '.',
        ';'      => '.'
    ]);

    /// $st = remove_entities($st);

    $st = rusTranslitHelper($st);

    // Транслитерация символов
    $translit = "Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;";
    $st = transliterator_transliterate($translit, $st);

    $st = str_replace(" ", "_", $st);

    $st = preg_replace('/[^A-Za-z0-9\-\_\.\~\+\,\!\(\)\/]/', '', $st);
    
    $st = preg_replace([
        '/_{2,}/',   // 2+ подчёркиваний → _
        '/-{2,}/',   // 2+ дефисов       → -
        '/\.{2,}/',  // 2+ точек         → .
    ], ['_', '-', '.'], $st);

    // $st = str_replace(";.", ";", $st);

    // $st = preg_replace('/[.,!?;:)\]\}\'"…]+$/u', '', $st);

    return '?'.$st;
}

*/




function urlPrep(string $st): string
{
    // Снять только первый ведущий ?
    if (isset($st[0]) && $st[0] === '?') {
        $st = substr($st, 1);
    }

    // 1) Декодировать сущности
    $st = html_entity_decode($st, ENT_QUOTES | ENT_HTML401, 'UTF-8');

    // 2) Супер-трим
    /// $st = mb_superTrim($st);

    // 3) Транслитерация
    $st = rusTranslitHelper($st);

    $tmp = transliterator_transliterate(
        'Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;',
        $st
    );
    if ($tmp !== false) {
        $st = $tmp;
    }

    // 4) Сегменты пути
    $parts = explode('/', $st);

    foreach ($parts as &$part) {
        $part = mb_superTrim($part);

        // Заменяем квадратные скобки до формирования URL.
        // Даже URL-кодированные [] превращают GET-параметр в массив в PHP.
        $part = str_replace(
            ['[', ']'],
            ['.lb.', '.rb.'],
            $part
        );

        // Пробелы -> _
        $part = preg_replace('/\s+/u', '_', $part);

        // Оставить только RFC3986 unreserved:
        // A-Z a-z 0-9 - _ . ~
        /// $part = preg_replace('/[^A-Za-z0-9._~-]+/', '', $part);

        // Схлопнуть повторы
        $part = preg_replace('/_{2,}/', '_', $part);
        $part = preg_replace('/-{2,}/', '-', $part);
        $part = preg_replace('/\.{2,}/', '.', $part);

        // Подчистить края
        $part = trim($part, '._-');

        // Финальный safeguard
        /// $part = rawurlencode($part);


        $part = preg_replace_callback(
            // НЕЛЬЗЯ РАЗРЕШАТЬ %
            '/[^A-Za-z0-9._~!(),+:;@$-]+/u',
            static function ($m) {
                return rawurlencode($m[0]);
            },
            $part
        );
    }
    unset($part);

    // Убрать пустые сегменты
    $parts = array_values(array_filter(
        $parts,
        static fn(string $p): bool => $p !== ''
    ));

    return '?' . implode('/', $parts);
}



/*
function urlPrep2($st) {

    // $st = ltrim($st, '?');

    // $st = mb_superTrim($st);
    
    $st = strtr($st, [

        // Валюты (популярные и редкие)
        '¤' => '.currency.',   // универсальный символ валюты
        '£' => '.pound.',      // британский фунт
        '¥' => '.yen.',        // японская и китайская валюта
        '€' => '.euro.',       // евро
        '₹' => '.inr.',        // индийская рупия
        '₨' => '.rp.',        // рупия (универсальная)
        '₩' => '.won.',        // южнокорейская вона
        '₪' => '.ils.',        // израильский шекель
        '₡' => '.crc.',        // коста-риканский колон
        '₢' => '.cruzeiro.',   // бразильский крузейро (устар.)
        '₣' => '.franc.',      // французский франк
        '₤' => '.lira.',       // итальянская лира
        '₥' => '.mill.',       // милль (1/1000 доллара)
        '₦' => '.ngn.',        // найра (Нигерия)
        '₧' => '.peseta.',     // песета (Испания, устар.)
        '₫' => '.vnd.',        // донг (Вьетнам)
        '₭' => '.kip.',        // кип (Лаос)
        '₮' => '.tugrik.',     // тугрик (Монголия)
        '₯' => '.drachma.',    // драхма (Греция, устар.)
        '₰' => '.pfennig.',    // пфенниг (Германия, истор.)
        '₱' => '.peso.',       // песо (Филиппины)
        '₲' => '.pyg.',        // гуарани (Парагвай)
        '₳' => '.austral.',    // аустраль (Аргентина, устар.)
        '₴' => '.uah.',        // гривна (Украина)
        '₵' => '.cedi.',       // седи (Гана)
        '₶' => '.livre.',      // ливр (Франция, истор.)
        '₷' => '.spesmilo.',  // спесмило (эсперанто)
        '₸' => '.tenge.',      // тенге (Казахстан)
        '₺' => '.try.',        // турецкая лира
        '฿' => '.thb.',        // бат (Таиланд)
        '₽' => '.rub.',        // российский рубль
        '₿' => '.btc.',        // биткоин
        '$' => '.doll.',       // доллар
    
        // Единицы измерения
        '′' => '.prime.',
        '″' => '.dprime.',
        'µ' => '.micro.',
        'Ω' => '.ohm.',
        '‰' => '.permil.',
        '‱' => '.permyriad.',
        '℉' => '.fah.',
        '℃' => '.cels.',
        'ℓ' => '.liter.',
        '℮' => '.estimated.',
        '㎏' => '.kg.',
        '㎜' => '.mm.',
        '㎝' => '.cm.',
        '㎞' => '.km.',
        '㎡' => '.m2.',
        '㎖' => '.ml.',
        '㎍' => '.mcg.',
        '㏄' => '.cc.',
    
        // '&@' => '&',            // Удаляется

        '@' => '.at.',          // Удаляется
        '%' => '.proc.',        // Удаляется
        '°' => '.deg.',         // Удаляется
        '{' => '.lfig.',        // Удаляется
        '}' => '.rfig.',        // Удаляется
        '=' => '.eq.',          // Удаляется
        '[' => '.lbrac.',       // Удаляется
        ']' => '.rbrac.',       // Удаляется
        '№' => '.Num.',          // Удаляется
        '|' => '.I.',           // Удаляется
        '\\' => '.bsl.',        // Удаляется
        ':' => '.col.',         // Удаляется
        '?' => '.qst.',         // Удаляется
        '*' => '.star.',        // Удаляется
    
        // Дополнительные, которых нет в whitelist
        '^' => '.pow.',
        /* '~' => '.tilde.', * / // оставлен только если ты захочешь удалять его
        '`' => '.bqt.',
        '¬' => '.not.',
        '©' => '.copy.',
        '®' => '.reg.',
        '™' => '.tm.',
        '§' => '.sect.',
        '×' => '.mult.',
        '÷' => '.div.',
        '‽' => '.interrobang.',
        '…' => '.dots.',
        '–' => '.ndash.',
        '—' => '.mdash.',
        '•' => '.bullet.',
        '«' => '.lq.',
        '»' => '.rq.'
        
    ]);
    

    /// $st = emojiToHtmlEntities($st);

    $st = strtr($st, [
        '&laquo;'=> '.lq.',
        '&raquo;'=> '.rq.',
     /* '\''     => '.apos.',
        '&#039;' => '.apos.', * /
        '&#39;'  => '-',
     /* '&#x27;' => '.apos.', * /
        '&#'     => '.',         // Обработка всех &#123; сущностей
     /* '"'      => '.quot.',
        '<'      => '.lt.',
        '>'      => '.gt.',
        '&lt;'   => '.lt.',
        '&gt;'   => '.gt.',
        '&quot;' => '.quot.', * /
        '&amp;'  => '.n.',
        '#' => '.sharp.',
     /* '&'      => '.',
        ';'      => '.',         
        ';.' => ';' * /

        '&'      => '.',
        ';'      => '.'
    ]);

    /// $st = remove_entities($st);

    $st = rusTranslitHelper($st);

    // Транслитерация символов
    $translit = "Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;";
    $st = transliterator_transliterate($translit, $st);

    // Убираем лишние пробелы, знаки и символы
    # $st = preg_replace('/[\s\xA0\x00]+/u', '-', $st);

    $st = str_replace(" ", "_", $st);

    // $st = preg_replace('/[^\x00-\x7F]/', '', $st);

    $st = preg_replace('/[^A-Za-z0-9\-\_\.\~\+\,\!\(\)\/]/', '', $st);

    $st = preg_replace([
        '/_{2,}/',   // 2+ подчёркиваний → _
        '/-{2,}/',   // 2+ дефисов       → -
        '/\.{2,}/',  // 2+ точек         → .
    ], ['_', '-', '.'], $st);

    // $st = str_replace(";.", ";", $st);

    // $st = preg_replace('/[.,!?;:)\]\}\'"…]+$/u', '', $st);

    return $st;
}
*/








/*
 * Подготовка идентификатора HTML-якоря.
 *
 * Результат предназначен только для:
 *
 *     id="..."
 *     href="#..."
 *
 * Для CSS-селекторов и querySelector() функция не предназначена.
 *
 * Уникальность якорей в пределах страницы проверяется отдельно.
 */
function htmlPrepID(string $st): string
{

    $st = normalize_entities_my($st);

    // Нормализовать пробелы
    $st = mb_superTrim($st);

    // Декодировать HTML-сущности
    $st = html_entity_decode(
        $st,
        ENT_QUOTES | ENT_HTML401,
        'UTF-8'
    );

    // Пользовательская транслитерация русского текста
    $st = rusTranslitHelper($st);

    // Транслитерация остальных письменностей
    $tmp = transliterator_transliterate(
        'Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;',
        $st
    );

    if($tmp !== false) {
        $st = $tmp;
    }

    // Пробелы преобразовать в подчёркивания
    $st = preg_replace('/\s+/u', '_', $st) ?? '';

    // Схлопнуть повторяющиеся разделители
    $st = preg_replace('/_{2,}/', '_', $st) ?? '';
    $st = preg_replace('/-{2,}/', '-', $st) ?? '';
    $st = preg_replace('/\.{2,}/', '.', $st) ?? '';

    // Удалить разделители по краям
    $st = trim($st, '._-');

    /*
     * Закодировать остальные символы через %XX.
     * Без изменений остаются: A-Z a-z 0-9 - _ . ~
     */
    $st = rawurlencode($st);

    // Гарантировать непустое значение
    if($st === '') {
        $st = 'anchor';
    }

    return $st;
}








function urlPrep2(string $st): string
{
    // Снять только первый ведущий ?
    /* if (isset($st[0]) && $st[0] === '?') {
        $st = substr($st, 1);
    } */

    // 1) Декодировать сущности
    $st = html_entity_decode($st, ENT_QUOTES | ENT_HTML401, 'UTF-8');

    // 2) Супер-трим
    /// $st = mb_superTrim($st);

    // 3) Транслитерация
    $st = rusTranslitHelper($st);

    $tmp = transliterator_transliterate(
        'Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;',
        $st
    );
    if ($tmp !== false) {
        $st = $tmp;
    }

    // 4) Сегменты пути
    $parts = explode('/', $st);

    foreach ($parts as &$part) {
        $part = mb_superTrim($part);

        // Пробелы -> _
        $part = preg_replace('/\s+/u', '_', $part);

        // Оставить только RFC3986 unreserved:
        // A-Z a-z 0-9 - _ . ~
        /// $part = preg_replace('/[^A-Za-z0-9._~-]+/', '', $part);

        // Схлопнуть повторы
        $part = preg_replace('/_{2,}/', '_', $part);
        $part = preg_replace('/-{2,}/', '-', $part);
        $part = preg_replace('/\.{2,}/', '.', $part);

        // Подчистить края
        $part = trim($part, '._-');

        // Финальный safeguard
        /// $part = rawurlencode($part);

        
        $part = preg_replace_callback(
            '/[^A-Za-z0-9_-]+/u',
            static function ($m) {
                return rawurlencode($m[0]);
            },
            $part
        );
    }
    unset($part);

    // Убрать пустые сегменты
    $parts = array_values(array_filter(
        $parts,
        static fn(string $p): bool => $p !== ''
    ));

    /// return '?' . implode('/', $parts);
    return implode('-', $parts);
}




function shrinkNameLenght($st) {

    // 1) вычищаем HTML-сущности (&nbsp; &#160; &#xA0; и т.п.)
    $st = remove_entities($st);

    // 2) сначала твой кастомный транслит для русского
    $st = rusTranslitHelper($st);

    // 3) потом общий ICU-транслит:
    //    - Any-Latin      — всё в латиницу
    //    - Latin-ASCII    — латиница → максимально "плоский" ASCII (é → e, ß → ss и т.п.)
    //    - [:Nonspacing Mark:] Remove — убирает диакритику, если осталась
    //    - NFC            — нормализует
    $translit = "Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC;";
    $st = transliterator_transliterate($translit, $st);

    // 4) оставляем только A–Z, a–z, 0–9
    $st = preg_replace('/[^a-z0-9]/i', '', $st);

    return $st;
}

function logInOutLink($logintxt, $logouttxt) {

    global $checkpermission;

    if($checkpermission) {

        return "<a href='?logout=1' rel='nofollow' title='Выход из системы'>".$logouttxt."</a>";

    } else {

        return "<a href='?login=1' rel='nofollow' title='Вход в систему'>".$logintxt."</a>";

    }

}

function checkMenuOrder($sanCheckTable) {
    global $errmsg;


    if((int)$sanCheckTable[0] !== 1) {
        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Порядок уровней меню не был соблюдён.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Порядок уровней меню не был соблюдён. ({$_SESSION["username"]}).</span>");
        return false;
    }


    $count = count($sanCheckTable);

    for ($i = 1; $i < $count; $i++) {
        if ($sanCheckTable[$i] - $sanCheckTable[$i - 1] >= 2) {
            $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Порядок уровней меню не был соблюдён.</strong></p>";
            mylog("<span style='color:DarkMagenta'>Порядок уровней меню не был соблюдён. ({$_SESSION["username"]}).</span>");
            return false;
        }
    }

    return true;
}

function sanCheckHor($check, $h) {

    global $numcache, $errmsg;
    #global $safeGet;

    #$index = $safeGet["pgmovedown"] - 1;

    $sanCheckTable = $numcache;

    /*
    if(!isset($sanCheckTable[$check])) {
        
        die();
    }
    */

    if(!is_int($check) || !is_int($h) /* || $check < 0 || $check >= sizeof($sanCheckTable) */ || $h < 1 || $h > 6 || !isset($sanCheckTable[$check])) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Недопустимое значение Уровня Страницы.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Недопустимое значение Уровня Страницы. (".$_SESSION["username"].").</span>");
        return false;

    /*
    } elseif($sanCheckTable[0] > 1) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Порядок уровней меню не был соблюдён.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Порядок уровней меню не был соблюдён. (".$_SESSION["username"].").</span>");
        return false; */

    } else {

        $sanCheckTable[$check] = $h;

        return checkMenuOrder($sanCheckTable);
    }
}

function sanCheckAdd($check, $h) {

    global $numcache, $errmsg, $ispageexist;

    $sanCheckTable = $numcache;

    if(!$ispageexist || !is_int($check) || !is_int($h) || /* $check < 1 || $check > sizeof($numcache) || */ $h < 1 || $h > 6 || !isset($sanCheckTable[$check-1])) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Недопустимое значение Уровня Страницы.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Недопустимое значение Уровня Страницы. (".$_SESSION["username"].").</span>");
        return false;

    /*
    } elseif($check == 1 && ($h == 1 || $h == 2)) {

        return true; */

    } else {

        array_insert_m(
            $sanCheckTable,
            $check,
            $h
        );

        return checkMenuOrder($sanCheckTable);
    }
}

function sanCheckDown(int $index) {

    global $numcache, $errmsg;

    $sanCheckTable = $numcache;

    if(!is_int($index) /* || $index < 0 */ || !isset($sanCheckTable[$index], $sanCheckTable[$index + 1]) /* || $index >= (sizeof($sanCheckTable) - 1) || ($index == 0 && $sanCheckTable[0] != $sanCheckTable[1]) */ ) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Недопустимое значение Уровня Страницы.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Недопустимое значение Уровня Страницы. (".$_SESSION["username"].").</span>");
        return false;

    } else {

        $item = $sanCheckTable[ $index ];
        $sanCheckTable[ $index ] = $sanCheckTable[ $index + 1 ];
        $sanCheckTable[ $index + 1 ] = $item;

        return checkMenuOrder($sanCheckTable);
    }
}

function sanCheckUp(int $index) {

    global $numcache, $errmsg;

    $sanCheckTable = $numcache;

    if(!is_int($index) /* || $index < 1 */ || !isset($sanCheckTable[$index], $sanCheckTable[$index - 1])) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Недопустимое значение Уровня Страницы.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Недопустимое значение Уровня Страницы. (".$_SESSION["username"].").</span>");
        return false;

    /*
    } elseif($index == 1 && $sanCheckTable[0] != $sanCheckTable[1]) {

        $errmsg = "<h1>ОШИБКА.</h1><p class='big'><strong>Порядок уровней меню не был соблюдён.</strong></p>";
        mylog("<span style='color:DarkMagenta'>Порядок уровней меню не был соблюдён. (".$_SESSION["username"].").</span>");
        return false; */

    } else {

        $item = $sanCheckTable[ $index ];
        $sanCheckTable[ $index ] = $sanCheckTable[ $index - 1 ];
        $sanCheckTable[ $index - 1 ] = $item;

        return checkMenuOrder($sanCheckTable);
    }
}

function pnotfound() {

    global $mainPageTitle;

    http_response_code(404);

    $mainPageTitle = "404. Страница не найдена.";

    return "<h1>404.</h1><p class='big'><strong>Страница не найдена.</strong></p>
            <p><strong>Попробуйте ВОСПОЛЬЗОВАТЬСЯ <a href='search.php'>ПОИСКОМ ПО САЙТУ</a>.</strong></p>";
}

function pforbidden() {

    global $mainPageTitle;

    http_response_code(403);

    $mainPageTitle = "403. Доступ запрещён.";

    return "<h1>403.</h1><p class='big'><strong>Доступ запрещён.</strong></p>";
}

/**
 * Возвращает индекс последней страницы (с нуля); для пустого файла — 0.
 * При $update = true принудительно пересчитывает строки и обновляет кэш.
 */
function calcTotPages(string $commaddr, int $limit, bool $update = false): int
{
    return calcCommentLastPage($commaddr, $limit, $update);
}

/**
 * Как calcTotPages(), но принимает число строк, рассчитанное под блокировкой записи.
 */
function calcTotPages2(int $commcount, string $commaddr, int $limit, bool $update = false): int
{
    return calcCommentLastPage($commaddr, $limit, $update, $commcount);
}

/**
 * Читаем и обновляем кэш под той же .wait-блокировкой, что и файл комментариев.
 * Кэш хранит число строк, поэтому подходит для любого $limit.
 */
function calcCommentLastPage(string $commaddr, int $limit, bool $update, ?int $commcount = null): int
{
    if ($limit <= 0) {
        die('PANIC: bad $limit');
    }

    global $waitFile;

    $commentsFile = "DATABASE/comments/" . $commaddr;
    $cacheFile = $commentsFile . ".pages-cache";
    $waitPath = $commentsFile . ".wait";

    if (!is_file($commentsFile)) {
        return 0;
    }

    $hasWriteLock = is_resource($waitFile) && stream_get_meta_data($waitFile)['uri'] === $waitPath;
    $readLock = $hasWriteLock ? false : lockStateFile($waitPath, LOCK_SH);
    $source = false;

    try {
        $canWriteCache = $hasWriteLock || $readLock !== false;
        $source = @fopen($commentsFile, 'rb');
        if ($source === false) {
            return 0;
        }

        // Версия файла выявляет устаревший кэш после сбоя между сохранением и обновлением кэша.
        $stat = fstat($source);
        $sourceVersion = $stat === false ? null : [
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
        ];

        if (!$update && $sourceVersion !== null && is_file($cacheFile)) {
            $fh = lockStateFile($cacheFile, LOCK_SH, 'rb');
            if ($fh !== false) {
                $raw = stream_get_contents($fh);
                fclose($fh);
                $cached = $raw === false ? null : json_decode($raw, true);

                if (is_array($cached) && isset($cached['commcount'], $cached['source'])
                    && $cached['source'] === $sourceVersion
                    && is_int($cached['commcount']) && $cached['commcount'] >= 0) {
                    return $cached['commcount'] > 0 ? intdiv($cached['commcount'] - 1, $limit) : 0;
                }
            }
        }

        // Готовый счётчик надёжен, только пока автор записи держит блокировку.
        if ($commcount === null || !$hasWriteLock) {
            $commcount = 0;
            while (($buffer = freadOrDie($source, 128 * 1024)) !== false && $buffer !== '') {
                $commcount += substr_count($buffer, "\n");
            }
        }

        $commcount = max(0, $commcount);
        if ($canWriteCache && $sourceVersion !== null) {
            $json = json_encode(['commcount' => $commcount, 'source' => $sourceVersion]);
            replaceFileContents($cacheFile, $json);
        }

        return $commcount > 0 ? intdiv($commcount - 1, $limit) : 0;
    } finally {
        if ($source !== false) {
            fclose($source);
        }
        if ($readLock !== false) {
            fclose($readLock);
        }
    }
}

function loadTplSess() {

    // Папка с шаблонами
    $templateDir = 'TEMPLATES/';

    // Получаем список директорий-шаблонов
    $templates = array_map('basename', glob($templateDir . '*.tpl', GLOB_ONLYDIR) ?: []);

    if (isset($_COOKIE['selected_template']) &&
        is_string($_COOKIE['selected_template']) &&
        in_array($_COOKIE['selected_template'], $templates, true))
    {

        return (string)$_COOKIE['selected_template'];
    }

    // Возвращаем шаблон по умолчанию, если ничего не выбрано
    return 'default.tpl';
}

// Функция для генерации формы выбора шаблона
function genTplForm() {

    $selectedTemplate = loadTplSess();

    // Папка с шаблонами
    $templateDir = 'TEMPLATES/';

    // Получаем список директорий-шаблонов
    $templates = array_map('basename', glob($templateDir . '*.tpl', GLOB_ONLYDIR) ?: []);

    // Генерируем HTML формы
    $html  = '<form method="post" id="templateForm">';
    $html .= '<label for="templateSelect">Выберите шаблон:</label>';
    $html .= '<select id="templateSelect" name="selected_template" onchange="document.getElementById(\'templateForm\').submit();">';

    // Генерируем опции для выпадающего списка
    foreach ($templates as $template) {
        $selected = ($template === $selectedTemplate) ? ' selected="selected"' : '';
        $html .= "<option value=\"$template\"$selected>" . ucfirst($template) . "</option>";
    }

    $html .= '</select><input type="submit" value="Да!" class="not-js" /></form>';

    // Выводим текущий выбранный шаблон
    return $html;
}

function convertQuotBlocks(simple_html_dom $html): simple_html_dom {
    // $html = str_get_html($htmlString);

    // ✅ Только контентные теги, без layout, media, JS и пр.
    $allowedTagsBlockquote = '<p><rich-paragraph><br><hr><strong><em><small><mark><del><ins><sub><sup>' .
                            '<span><code><pre><kbd><samp><var><dfn><abbr><time><q><cite>' .
                            '<ul><ol><li><dl><dt><dd>' .
                            '<table><thead><tbody><tfoot><tr><td><th>' .
                            '<a><bdi><bdo><wbr><img>';

    $allowedTagsFigcaption = '<strong><em><small><mark><del><ins><sub><sup>' .
                            '<span><code><kbd><samp><var><dfn><abbr><time><q><cite>' .
                            '<a><bdi><bdo><wbr><br><img>';

    foreach (iterator_to_array($html->find('div.my-quot'), false) as $quotBlock) {
    // foreach ($html->find('div.my-quot') as $quotBlock) {

        // Удалить вложенные .my-quot, собрав их в массив перед удалением
        foreach (iterator_to_array($quotBlock->find('div.my-quot'), false) as $nested) {
            $nested->outertext = '';
        }

        // Найти первого автора
        $author = '';
        $authorSpan = $quotBlock->find('span.my-quot-author', 0);
        if($authorSpan) {
            $author = $authorSpan->innertext;
            $authorSpan->outertext = '';
        }

        // Удалить остальных авторов
        foreach (iterator_to_array($quotBlock->find('span.my-quot-author'), false) as $extraAuthor) {
            $extraAuthor->outertext = '';
        }

        // Очистка содержимого от лишних тегов
        # $quote = mb_softTrim($quotBlock->innertext);
        $quoteClean = mb_softTrim(normalize_entities_my(strip_tags($quotBlock->innertext, $allowedTagsBlockquote)));
        $authorClean = mb_superTrim(normalize_entities_my(strip_tags($author, $allowedTagsFigcaption)));

        // Сборка итогового HTML
        $figureHtml = "<figure class='my-blockquote clearfix'><blockquote>$quoteClean</blockquote>";
        if($authorClean) {
            $figureHtml .= "<figcaption>$authorClean</figcaption>";
        }
        $figureHtml .= "</figure>";

        // Замена цитатного блока
        $quotBlock->outertext = $figureHtml;
    }

    // Удалить всех .my-quot-author вне цитат
    foreach (iterator_to_array($html->find('span.my-quot-author'), false) as $orphanAuthor) {
        $orphanAuthor->outertext = '';
    }

    // return $html->save();

    return $html;
}

function parseSpoilers(simple_html_dom $html): simple_html_dom {
    // Сохраняем все спойлеры в массив и переворачиваем порядок
    $spoilers = array_reverse(iterator_to_array($html->find('div.spoiler-blk'), false));

    foreach ($spoilers as $spoiler) {
        $spoilerContent = $spoiler->innertext;

        $newContent = '<summary class="spoiler-tgl">Спойлер</summary>' . $spoilerContent;

        $spoiler->outertext = '<details class="spoiler-blk clearfix">' . $newContent . '</details>';
    }

    return $html;
}

/** Обрабатывает исходный HTML один раз при выводе статьи или перед записью комментария. */
function wrap_images_with_figure(simple_html_dom $html): simple_html_dom {
    // Корень домена на диске; каталог установки CMS может быть вложенным.
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $root = $documentRoot !== '' ? realpath($documentRoot) : false;
    $rootPrefix = $root === false ? null : rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    // Каталог URL текущей страницы: /cms/ и /cms/index.php дают /cms/.
    $requestPath = explode('?', $_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? '/'), 2)[0];
    $pageDirectory = substr($requestPath, 0, (int) strrpos($requestPath, '/') + 1);

    foreach ($html->find('img') as $img) {
        $img->setAttribute('loading', 'eager');

        $src = $img->getAttribute('src');
        $src = is_string($src) ? $src : '';

        // Разобрать src, чтобы использовать путь для поиска файла на диске.
        $url = parse_url($src);
        $urlPath = is_array($url) ? ($url['path'] ?? '') : '';

        if ($rootPrefix !== null && $urlPath !== '' && !isset($url['scheme']) && !isset($url['host'])) {
            $path = rawurldecode(str_starts_with($urlPath, '/') ? $urlPath : $pageDirectory . $urlPath);
            $file = str_contains($path, "\0") ? false : realpath($rootPrefix . ltrim($path, '/'));

            // Читаем размеры только у доступного файла внутри корня сайта.
            $size = $file !== false && str_starts_with($file, $rootPrefix) && is_file($file) && is_readable($file)
                ? @getimagesize($file)
                : false;
            if ($size !== false && $size[0] > 0 && $size[1] > 0) {
                $img->setAttribute('loading', 'lazy');
                if (!$img->hasAttribute('width') && !$img->hasAttribute('height')) {
                    $img->setAttribute('width', (string) $size[0]);
                    $img->setAttribute('height', (string) $size[1]);
                }

                $version = @filemtime($file);
                $query = $url['query'] ?? '';
                // Строка query сохраняется в исходном виде. Проверяем только конфликт имён.
                @parse_str($query, $parameters);
                if ($version !== false && !array_key_exists($version, $parameters)) {
                    $separator = $query === '' || str_ends_with($query, '&') ? '' : '&';
                    $fragment = isset($url['fragment']) ? '#' . $url['fragment'] : '';
                    $img->setAttribute('src', $urlPath . '?' . $query . $separator . $version . $fragment);
                }
            }
        }

        $alt = $img->getAttribute('alt');
        if (!is_string($alt) || $alt === '') {
            continue;
        }

        // HTML Purifier может взять basename() полного src до нормализации URL.
        $filename = basename(str_replace('\\', '/', $urlPath));
        $filenameAlts = [rawurldecode(basename($src)), rawurldecode($filename)];

        $caption = mb_superTrim(htmlspecialchars($alt, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $captionText = htmlspecialchars_decode($caption, ENT_NOQUOTES);
        $altVariants = [$alt, $captionText, rawurldecode($alt), rawurldecode($captionText)];

        if ($captionText !== '' && array_intersect($altVariants, $filenameAlts) === []) {
            $img->outertext = '<figure class="fig-img clearfix">'
                . $img->outertext
                . '<figcaption>' . $caption . '</figcaption>'
                . '</figure>';
        }
    }

    return $html;
}

function convert_infoboxes_to_aside(simple_html_dom $html): simple_html_dom {

    // Меняем каждый элемент, не влияя на итерацию
    foreach ($html->find('div.infobox, div.ibox-red, div.ibox-blue, div.ibox-green') as $node) {
        $node->tag = 'aside';
        $node->setAttribute('aria-label', 'Инфобокс');
        
        $currentClass = $node->getAttribute('class');

        /*    ПОЧИЩЕНО ПУРИФАЕРОМ, оставлено как страховка */

        $currentClass = preg_replace('/[^a-z0-9 _-]+/i', ' ', $currentClass); // всё лишнее → пробел
        $currentClass = trim(preg_replace('/\s+/', ' ', $currentClass));      // сжать пробелы
        

        /// $currentClass = emojiToHtmlEntities($currentClass);

        /// $currentClass = remove_entities($currentClass);

        $node->setAttribute('class', $currentClass . ' clearfix');
    }

    return $html;
}

function ulFix(simple_html_dom $html): simple_html_dom {

    // Найдём все <ul class="ul-fix">
    foreach ($html->find('ul, ol') as $ul) {
        // Безопасная копия узлов для итерации
        $nodes = array_reverse(iterator_to_array($ul->nodes));

        foreach ($nodes as $node) {
            if ($node instanceof simple_html_dom_node && $node->tag !== 'li') {
                $node->outertext = ""; // Удаляем не затрагивая вложенные <li>
            }
        }
    }

    return $html;
}

/**
 * Добавляет CSS-класс(ы) ко всем <ul>.
 *
 * @param simple_html_dom $html   DOM-объект из Simple HTML DOM
 * @param string $classes        "my-class" или "a b c" (несколько через пробел)
 * @param callable|null $filter  function(simple_html_dom_node $ul): bool — вернуть true, чтобы добавить класс к конкретному <ul>
 * @return simple_html_dom       Тот же DOM (модифицируется на месте)
 */
function addClassToAllUl(simple_html_dom $html, string $classes, ?callable $filter = null): simple_html_dom {
    // Разобьём классы по пробелам и уберём пустые
    $toAdd = preg_split('/\s+/', trim($classes)) ?: [];
    $toAdd = array_values(array_filter($toAdd, fn($c) => $c !== ''));

    if (!$toAdd) return $html;

    foreach ($html->find('ul') as $ul) {
        if ($filter && !$filter($ul)) {
            continue;
        }
        // Достаём уже существующие классы (поддержка разных форков Simple HTML DOM)
        $existing = '';
        if (property_exists($ul, 'class')) {
            $existing = (string)$ul->class;
        } elseif (method_exists($ul, 'getAttribute')) {
            $existing = (string)$ul->getAttribute('class');
        }

        /*    ПОЧИЩЕНО ПУРИФАЕРОМ, оставлено как страховка */

        $existing = preg_replace('/[^a-z0-9 _-]+/i', ' ', $existing); // всё лишнее → пробел
        /// $existing = trim(preg_replace('/\s+/', ' ', $existing));      // сжать пробелы
        

        /// $existing = emojiToHtmlEntities($existing);

        /// $existing = remove_entities($existing);

        // В сет превратим, чтобы не было дублей
        $current = preg_split('/\s+/', trim($existing)) ?: [];
        $set = [];
        foreach ($current as $c) { if ($c !== '') $set[$c] = true; }

        foreach ($toAdd as $c) {
            if (!isset($set[$c])) $set[$c] = true;
        }

        $new = implode(' ', array_keys($set));

        // Записываем обратно (с учётом разных API)
        if (method_exists($ul, 'setAttribute')) {
            $ul->setAttribute('class', $new);
        } else {
            $ul->class = $new;
        }
    }
    return $html;
}

/**
 * Заменяет все <span> на семантику
 *
 * @param simple_html_dom $html
 * @return simple_html_dom
 */
function replaceSemanticSpans(simple_html_dom $html): simple_html_dom {
    // Сохраняем найденные узлы в отдельный массив
    $spans = $html->find('span[style]');
    
    $spans = array_reverse($spans);

    foreach ($spans as $span) {

        $style = $span->getAttribute('style');

        if (stripos($style, 'line-through') !== false) {
            $span->outertext = '<del>' . $span->innertext . '</del>';
            continue;
        }

        if (stripos($style, 'underline') !== false) {
            $span->outertext = '<u>' . $span->innertext . '</u>';
            continue;
        }
    }

    return $html;
}

// $html = replaceSemanticSpans($html);


function replaceBr(simple_html_dom $html): simple_html_dom
{
    // Снимок элементов, чтобы безопасно менять DOM во время обхода
    $brs = iterator_to_array($html->find('br'), false);

    foreach ($brs as $br) {
        $br->outertext = "\n";
    }

    return $html;
}



function replaceParagraphs(simple_html_dom $html): simple_html_dom
{
    // Безопасный снимок массива элементов
    $paragraphs = iterator_to_array($html->find('p'), false);

    foreach ($paragraphs as $p) {
        $p->tag = 'rich-paragraph';

        if (!isset($p->attr['role'])) {
            $p->attr['role'] = 'paragraph';
        }
    }

    return $html;
}



/** @return resource|false */
function lockNavigationCaches() {
    $path = 'DATABASE/lock/navigation-cache.lock';
    return lockStateFile($path, LOCK_EX) ?: lockStateFile($path, LOCK_EX, 'rb');
}

function refreshCaches() {
    global $navigationCacheLock;

    $alreadyLocked = is_resource($navigationCacheLock);
    $lock = $alreadyLocked ? $navigationCacheLock : lockNavigationCaches();
    if($lock === false) {
        return;
    }

    try {
        foreach(['DATABASE/DB/DB-TOC-Cache.txt', 'DATABASE/DB/SEO-Cache.txt', 'DATABASE/DB/MenuCache.txt',
                 'sitemap.txt', 'sitemap.xml'] as $cache) {
            @unlink($cache);
        }
    } finally {
        if(!$alreadyLocked) {
            fclose($lock);
        }
    }
}

function getCommCount($commaddr) {
    $count = loadCommentCount($commaddr);
    return $count === null ? '' : "<span class='pgCommCnt' title='Комментарии'>&nbsp;(".$count.")</span>";
}

/*
function unwrapParagraphsAfterDiv($html) {
    return preg_replace_callback(
        '#</div>(.*?)</p>#is',
        function ($matches) {
            // Быстрое игнорирование <p — без копирования строки
            if(stripos($matches[1], '<p>') !== false || stripos($matches[1], '<p ') !== false) {
                return $matches[0];
            }

            return '</div>' . $matches[1];
        },
        $html
    );
}
*/





function seoLinkDecode(int $num) {
    global $seoNumEncode;

    // Проверка диапазона и значений
    if(array_key_exists($num, $seoNumEncode)) {
        return (int)$seoNumEncode[$num];
    }

    return (int)1;
}

function seoMoveNum2End($addr) {

    $addr = ltrim($addr, "?");

    $linkArr = explode("/", $addr);

    // Удаляем первый элемент и сохраняем его
    $first = array_shift($linkArr);

    // Добавляем его в конец
    array_push($linkArr, $first);

    return "?".implode("/", $linkArr);
}

function seoNumGet() {

    $str = $_SERVER["QUERY_STRING"] ?? '';

    $str = explode("&", $str)[0];

    $arr = explode("/", $str);

    $str = (int)end($arr);

    return seoLinkDecode($str);
}

function skipCache(string $filepath): string {
    $mTime = 0;

    if (is_file($filepath)) {
        $mTime = (int)@filemtime($filepath);
    }

    $separator = (strpos($filepath, '?') === false) ? '?' : '&';

    return $filepath . $separator . $mTime;
}

function normalize_entities_my(string $text): string {
    // HTML5: маппинг C1 (0x80–0x9F) → Unicode
    static $cp1252 = [
        0x80=>0x20AC, 0x82=>0x201A, 0x83=>0x0192, 0x84=>0x201E,
        0x85=>0x2026, 0x86=>0x2020, 0x87=>0x2021, 0x88=>0x02C6,
        0x89=>0x2030, 0x8A=>0x0160, 0x8B=>0x2039, 0x8C=>0x0152,
        0x8E=>0x017D, 0x91=>0x2018, 0x92=>0x2019, 0x93=>0x201C,
        0x94=>0x201D, 0x95=>0x2022, 0x96=>0x2013, 0x97=>0x2014,
        0x98=>0x02DC, 0x99=>0x2122, 0x9A=>0x0161, 0x9B=>0x203A,
        0x9C=>0x0153, 0x9E=>0x017E, 0x9F=>0x0178
    ];
    $fixNum = static function(int $num) use ($cp1252): int {
        if ($num === 0 || $num > 0x10FFFF || ($num >= 0xD800 && $num <= 0xDFFF)) {
            return 0xFFFD; // замена: ноль, вне диапазона, суррогаты
        }
        if ($num >= 0x80 && $num <= 0x9F && isset($cp1252[$num])) {
            return $cp1252[$num]; // HTML5 правило для C1
        }
        return $num;
    };
    $toDecEnt = static function(int $num) use ($fixNum): string {
        return '&#' . $fixNum($num) . ';';
    };

    // 1) Десятичные: убираем лидирующие нули + правим диапазоны
    $text = preg_replace_callback('/&#0*(\d+);/', static function ($m) use ($toDecEnt) {
        return $toDecEnt((int)$m[1]);
    }, $text);

    // 2) Шестнадцатеричные: к десятичным + правим диапазоны
    $text = preg_replace_callback('/&#x0*([0-9a-f]+);/i', static function ($m) use ($toDecEnt) {
        $digits = ltrim($m[1], '0');

        // Кодовая точка Unicode занимает не более шести hex-цифр.
        // Не передаём длинные числа в hexdec(): он может вернуть float.
        if (strlen($digits) > 6) {
            return $toDecEnt(0xFFFD);
        }

        return $toDecEnt($digits === '' ? 0 : (int)hexdec($digits));
    }, $text);

    // 3) Именованные → нижний регистр (канон для HTML)
    /*
    $text = preg_replace_callback('/&[a-z][a-z0-9]*;/i', static function ($m) {
        return strtolower($m[0]);
    }, $text);
    */

    // 4) Экранируем «голые» &
    $text = preg_replace('/&(?![a-z][a-z0-9]*;|#\d+;|#x[0-9a-f]+;)/i', '&amp;', $text);

    return $text;
}

function escape_amp_txtarea(string $text): string
{
    return str_replace("&", "&amp;", $text);
}

function parseContentHtml(string $escapedHtml): simple_html_dom|false
{
    $html = str_get_html($escapedHtml, false, true, 'UTF-8', false);
    if($html === false) {
        return false;
    }

    // Текст остаётся экранированным. Сериализатор сам экранирует значения атрибутов.
    foreach($html->nodes as $node) {
        foreach($node->attr as $name => $value) {
            if(!is_string($value)) {
                continue;
            }
            $node->attr[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if(($node->_[HDOM_INFO_QUOTE][$name] ?? null) === HDOM_QUOTE_NO) {
                $node->_[HDOM_INFO_QUOTE][$name] = HDOM_QUOTE_DOUBLE;
            }
        }
    }

    return $html;
}

// Небольшой генератор ASCII-токена (на случай старых PHP без random_bytes)
function _typo_token($prefix)
{
    if (function_exists('random_bytes')) {
        return '[[' . $prefix . '_' . bin2hex(random_bytes(8)) . ']]';
    }
    $u = uniqid($prefix . '_', true);
    $u = str_replace(array('.', ' '), '', $u);
    return '[[' . $u . ']]';
}

/**
 * Прячет содержимое <code> и <pre> целиком, сохраняя исходную HTML-разметку.
 * null — ошибка разбора; вызывающий код должен вернуть исходный HTML.
 *
 * @param array<string, string> $blocks Токены и исходные фрагменты для strtr().
 */
function protect_code_blocks(string $html, array &$blocks): ?string
{
    $blocks = [];

    if (stripos($html, '<code') === false && stripos($html, '<pre') === false) {
        return $html;
    }

    // Комментарии и CDATA непрозрачны; > в кавычках не завершает тег.
    $markupPattern = <<<'REGEX'
~<!--.*?(?:-->|$)|<!\[CDATA\[.*?(?:\]\]>|$)|<\?.*?(?:\?>|$)|<[!/]?[A-Za-z](?:[^"'<>]|"[^"]*"|'[^']*')*>~s
REGEX;
    if (preg_match_all($markupPattern, $html, $matches, PREG_OFFSET_CAPTURE) === false) {
        return null;
    }

    do {
        $prefix = _typo_token('CODE');
    } while (str_contains($html, $prefix));

    $stack = [];
    $out = '';
    $cursor = 0;

    foreach ($matches[0] as [$markup, $offset]) {
        if (preg_match('~\A<(/?)(code|pre)(?=[\s/>])~i', $markup, $tag) !== 1) {
            continue;
        }

        $name = strtolower($tag[2]);

        if ($tag[1] === '') {
            if (preg_match('~/\s*>\z~', $markup) === 1) {
                continue;
            }

            if ($stack === []) {
                $end = $offset + strlen($markup);
                $out .= substr($html, $cursor, $end - $cursor);
                $cursor = $end;
            }

            $stack[] = $name;
            continue;
        }

        $level = array_search($name, array_reverse($stack, true), true);
        if ($level === false) {
            continue;
        }

        $stack = array_slice($stack, 0, $level);
        if ($stack !== []) {
            continue;
        }

        $token = $prefix . ':' . count($blocks);
        $blocks[$token] = substr($html, $cursor, $offset - $cursor);
        $out .= $token;
        $cursor = $offset;
    }

    // Незакрытый блок защищаем до конца исходной строки.
    if ($stack !== []) {
        $token = $prefix . ':' . count($blocks);
        $blocks[$token] = substr($html, $cursor);
        return $out . $token;
    }

    return $out . substr($html, $cursor);
}

/**
 * 1) Перед типографом: прячет " -- " только внутри <code ...>...</code>
 *    Возвращает новый HTML, а уникальный токен кладёт в $ctx['ddash_token'].
 */
function protect_code_double_hyphen($html, &$ctx)
{
    // Уникальный токен на прогон (ASCII-only, чтобы типограф точно не "улучшил")
    if (empty($ctx['ddash_token'])) {
        /// $ctx['ddash_token'] = '[[DDASH_' . bin2hex(random_bytes(8)) . ']]';
        $ctx['ddash_token'] =  _typo_token('DDASH');
    }
    $token = $ctx['ddash_token'];

    $out = '';
    $pos = 0;

    while (true) {
        $start = stripos($html, '<code', $pos);
        if ($start === false) {
            $out .= substr($html, $pos);
            break;
        }

        // Всё до <code...
        $out .= substr($html, $pos, $start - $pos);

        // Конец открывающего тега <code ...>
        // Символ > внутри кавычек атрибута не завершает тег.
        $tagEnd = $start + 5;
        $quote = null;
        $length = strlen($html);
        while ($tagEnd < $length) {
            $char = $html[$tagEnd];
            if ($quote !== null) {
                if ($char === $quote) $quote = null;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '>') {
                break;
            }
            $tagEnd++;
        }
        if ($tagEnd >= $length) {
            // битый HTML — дописываем остаток как есть
            $out .= substr($html, $start);
            break;
        }

        $openTag = substr($html, $start, $tagEnd - $start + 1);
        $out .= $openTag;

        $contentStart = $tagEnd + 1;

        // Ищем закрывающий </code>
        $close = stripos($html, '</code>', $contentStart);
        if ($close === false) {
            // нет закрывающего тега — дописываем остаток как есть
            $out .= substr($html, $contentStart);
            break;
        }

        // Содержимое code (как сырой HTML/текст)
        $content = substr($html, $contentStart, $close - $contentStart);

        // Прячем только точное " -- " (пробелы по краям)
        $content = str_replace(' -- ', $token, $content);

        $out .= $content;
        $out .= '</code>';

        $pos = $close + 7; /// strlen('</code>');
    }

    return $out;
}

/**
 * 2) После типографа: возвращает плейсхолдер обратно в " -- "
 */
function restore_code_double_hyphen($html, $ctx)
{
    $token = isset($ctx['ddash_token']) ? $ctx['ddash_token'] : '';
    if ($token === '') {
        return $html;
    }
    return str_replace($token, ' -- ', $html);
}

/**
 * Быстрый кавычкер «ёлочки» со скоупом по HTML-тегам.
 * Оптимизация: пишет в выход кусками.
 * Важно: распознаёт только "&quot;" (нижний регистр), без "&QUOT;".
 */
function typograph_guillemets($html)
{
    $len = strlen($html);
    $chunks = array();

    $stack = array();
    $stack[] = array('tag' => null, 'open' => false, 'lastOpenIdx' => null, 'lastOpenTok' => null);

    static $void = null;
    if ($void === null) {
        $void = array(
            'area'=>1,'base'=>1,'br'=>1,'col'=>1,'embed'=>1,'hr'=>1,'img'=>1,'input'=>1,'link'=>1,
            'meta'=>1,'param'=>1,'source'=>1,'track'=>1,'wbr'=>1
        );
    }

    $i = 0;
    while ($i < $len) {

        // Быстро скидываем обычный текст куском до ближайшего спец-символа (<, ", &)
        $span = strcspn($html, '<"&', $i);
        if ($span > 0) {
            $chunks[] = substr($html, $i, $span);
            $i += $span;
            continue;
        }

        $ch = $html[$i];

        // ── 1) ТЕГ / КОММЕНТ / DOCTYPE / PI ─────────────────────────────
        if ($ch === '<') {

            // HTML comment <!-- ... -->
            if ($i + 4 <= $len && substr($html, $i, 4) === '<!--') {
                $end = strpos($html, '-->', $i + 4);
                if ($end === false) {
                    $chunks[] = substr($html, $i);
                    break;
                }
                $chunks[] = substr($html, $i, $end - $i + 3);
                $i = $end + 3;
                continue;
            }

            // Ищем '>' с учётом кавычек в атрибутах
            $j = $i + 1;
            $q = null;
            while ($j < $len) {
                $c = $html[$j];
                if ($q !== null) {
                    if ($c === $q) $q = null;
                } else {
                    if ($c === '"' || $c === "'") $q = $c;
                    else if ($c === '>') break;
                }
                $j++;
            }

            if ($j >= $len) {
                $chunks[] = substr($html, $i);
                break;
            }

            $tag = substr($html, $i, $j - $i + 1);
            $chunks[] = $tag;

            // Декларации пропускаем
            $tag2 = ltrim($tag);
            if (isset($tag2[1]) && ($tag2[1] === '!' || $tag2[1] === '?')) {
                $i = $j + 1;
                continue;
            }

            $isClose = (isset($tag2[1]) && $tag2[1] === '/');
            $trimTag = rtrim($tag);
            $isSelf  = (substr($trimTag, -2) === '/>');

            // Имя тега
            $name = '';
            $tlen = strlen($tag2);

            if ($isClose) {
                $k = 2;
                while ($k < $tlen && $tag2[$k] === ' ') $k++;
                while ($k < $tlen) {
                    $c = $tag2[$k];
                    if ($c === '>' || $c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === '/') break;
                    $name .= $c;
                    $k++;
                }
            } else {
                $k = 1;
                while ($k < $tlen && $tag2[$k] === ' ') $k++;
                while ($k < $tlen) {
                    $c = $tag2[$k];
                    if ($c === '>' || $c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === '/') break;
                    $name .= $c;
                    $k++;
                }
            }

            $nameLower = strtolower($name);

            if ($isClose) {
                $match = -1;
                for ($s = count($stack) - 1; $s > 0; $s--) {
                    if ($stack[$s]['tag'] === $nameLower) { $match = $s; break; }
                }

                if ($match !== -1) {
                    for ($s = count($stack) - 1; $s >= $match; $s--) {
                        if ($stack[$s]['open'] && $stack[$s]['lastOpenIdx'] !== null) {
                            $idx = $stack[$s]['lastOpenIdx'];
                            $tok = $stack[$s]['lastOpenTok'];
                            $chunks[$idx] = ($tok !== null) ? $tok : '"';
                        }
                    }
                    while (count($stack) > $match) {
                        array_pop($stack);
                    }
                }

            } else {
                if (!$isSelf && $nameLower !== '' && !isset($void[$nameLower])) {
                    $stack[] = array('tag' => $nameLower, 'open' => false, 'lastOpenIdx' => null, 'lastOpenTok' => null);
                }
            }

            $i = $j + 1;
            continue;
        }

        // ── 2) ТЕКСТ: " и &quot; ─────────────────────────────────────────
        $top = count($stack) - 1;

        // Только &quot; (строго нижний регистр)
        if ($ch === '&' && $i + 6 <= $len) {
            $cand = substr($html, $i, 6);
            if ($cand === '&quot;') {
                if (!$stack[$top]['open']) {
                    $chunks[] = '«';
                    $stack[$top]['open'] = true;
                    $stack[$top]['lastOpenIdx'] = count($chunks) - 1;
                    $stack[$top]['lastOpenTok'] = '&quot;'; // фиксировано
                } else {
                    $chunks[] = '»';
                    $stack[$top]['open'] = false;
                    $stack[$top]['lastOpenIdx'] = null;
                    $stack[$top]['lastOpenTok'] = null;
                }
                $i += 6;
                continue;
            }

            $chunks[] = '&';
            $i++;
            continue;
        }

        // обычная "
        if ($ch === '"') {
            if (!$stack[$top]['open']) {
                $chunks[] = '«';
                $stack[$top]['open'] = true;
                $stack[$top]['lastOpenIdx'] = count($chunks) - 1;
                $stack[$top]['lastOpenTok'] = '"';
            } else {
                $chunks[] = '»';
                $stack[$top]['open'] = false;
                $stack[$top]['lastOpenIdx'] = null;
                $stack[$top]['lastOpenTok'] = null;
            }
            $i++;
            continue;
        }

        $chunks[] = $ch;
        $i++;
    }

    // Финальный откат всех уровней
    for ($s = count($stack) - 1; $s >= 0; $s--) {
        if ($stack[$s]['open'] && $stack[$s]['lastOpenIdx'] !== null) {
            $idx = $stack[$s]['lastOpenIdx'];
            $tok = $stack[$s]['lastOpenTok'];
            $chunks[$idx] = ($tok !== null) ? $tok : '"';
        }
    }

    return implode('', $chunks);
}

/**
 * Перед типографом: прячет кавычки внутри <code>:
 *   1) "      -> DQUOTE token
 *   2) &quot;  -> EQUOT token (ТОЛЬКО нижний регистр, без &QUOT;)
 *
 * Хранит токены в $ctx['dquote_token'], $ctx['equot_token']
 */
function protect_code_quotes($html, &$ctx)
{
    if (empty($ctx['dquote_token'])) $ctx['dquote_token'] = _typo_token('DQUOTE');
    if (empty($ctx['equot_token']))  $ctx['equot_token']  = _typo_token('EQUOTE');

    $dq = $ctx['dquote_token'];
    $eq = $ctx['equot_token'];

    $out = '';
    $pos = 0;

    while (true) {
        $start = stripos($html, '<code', $pos);
        if ($start === false) {
            $out .= substr($html, $pos);
            break;
        }

        $out .= substr($html, $pos, $start - $pos);

        // Символ > внутри кавычек атрибута не завершает тег.
        $tagEnd = $start + 5;
        $quote = null;
        $length = strlen($html);
        while ($tagEnd < $length) {
            $char = $html[$tagEnd];
            if ($quote !== null) {
                if ($char === $quote) $quote = null;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '>') {
                break;
            }
            $tagEnd++;
        }
        if ($tagEnd >= $length) {
            $out .= substr($html, $start);
            break;
        }

        $out .= substr($html, $start, $tagEnd - $start + 1);

        $contentStart = $tagEnd + 1;

        $close = stripos($html, '</code>', $contentStart);
        if ($close === false) {
            $out .= substr($html, $contentStart);
            break;
        }

        $content = substr($html, $contentStart, $close - $contentStart);

        // 1) Прячем обычные "
        $content = str_replace('"', $dq, $content);

        // 2) Прячем только &quot; (нижний регистр)
        $content = str_replace('&quot;', $eq, $content);

        $out .= $content;
        $out .= '</code>';

        $pos = $close + 7; // strlen('</code>') == 7
    }

    return $out;
}

/**
 * После типографа: возвращает кавычки внутри <code> обратно.
 */
function restore_code_quotes($html, $ctx)
{
    $dq = isset($ctx['dquote_token']) ? $ctx['dquote_token'] : '';
    $eq = isset($ctx['equot_token'])  ? $ctx['equot_token']  : '';

    if ($dq !== '') {
        $html = str_replace($dq, '"', $html);
    }

    if ($eq !== '') {
        $html = str_replace($eq, '&quot;', $html);
    }

    return $html;
}

/**
 * Оформляет тире, кавычки и многоточия, расставляет неразрывные пробелы.
 *
 * @param string $text          Входной текст
 * @param bool   $useHtmlNbsp   true  = использовать "&nbsp;"
 *                              false = использовать U+00A0 (символ NBSP)
 *
 * @return string
 */
function ru_nbsp_typograf(string $text, bool $useHtmlNbsp = false): string
{
    $codeBlocks = [];
    $protected = protect_code_blocks($text, $codeBlocks);
    if ($protected === null) {
        return $text;
    }
    $text = $protected;

    // Неразрывный пробел и тире
    $nbsp  = $useHtmlNbsp ? '&nbsp;' : "\u{00A0}";
    $mdash = $useHtmlNbsp ? '&mdash;' : '—';


    // Теги и комментарии сохраняем отдельно от текста. В атрибутах допустим >.
    $markupPattern = <<<'REGEX'
~(<!--.*?(?:-->|$)|<!\[CDATA\[.*?(?:\]\]>|$)|<\?.*?(?:\?>|$)|<[!/]?[A-Za-z](?:[^"'<>]|"[^"]*"|'[^']*')*>)~s
REGEX;
    $parts = preg_split($markupPattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return strtr($text, $codeBlocks);
    }

    // ── 1) Устойчивые обороты, сокращения, тире ────────────────────
    //    (без предлогов/союзов — их обрабатываем отдельно ниже)
    $search = [
        // 1) Устойчивые обороты (строчные)
        ' т. е.',
        ' т.е.',
        ' т. к.',
        ' т.к.',
        ' т. о.',
        ' т.о.',
        ' и т. д.',
        ' и т.д.',
        ' и т. п.',
        ' и т.п.',
        ' в т. ч.',
        ' в т.ч.',

        // 3A) Сокращения, прилипают к ПРЕДЫДУЩЕМУ слову/числу (NBSP до сокращения)
        ' г.',
        ' гг.',

        // 3B) Сокращения, прилипают к СЛЕДУЮЩЕМУ слову/числу (NBSP после сокращения)
        ' ул. ',
        ' просп. ',
        ' пр-т ',
        ' д. ',
        ' кв. ',
        ' рис. ',
        ' табл. ',
        ' ст. ',
        ' стр. ',
        ' гл. ',
        ' им. ',
        ' № ',

        // 4) &mdash; (типографское тире)
        ' -- ',
        // '&amp;@amp;',
    ];

    $replace = [
        // 1) Устойчивые обороты: NBSP между частями
        ' т.' . $nbsp . 'е.',
        ' т.' . $nbsp . 'е.',
        ' т.' . $nbsp . 'к.',
        ' т.' . $nbsp . 'к.',
        ' т.' . $nbsp . 'о.',
        ' т.' . $nbsp . 'о.',
        ' и' . $nbsp . 'т.' . $nbsp . 'д.',
        ' и' . $nbsp . 'т.' . $nbsp . 'д.',
        ' и' . $nbsp . 'т.' . $nbsp . 'п.',
        ' и' . $nbsp . 'т.' . $nbsp . 'п.',
        ' в' . $nbsp . 'т.' . $nbsp . 'ч.',
        ' в' . $nbsp . 'т.' . $nbsp . 'ч.',

        // 3A) Липнут к предыдущему: 2025&nbsp;г., 1941–1945&nbsp;гг.
        $nbsp . 'г.',
        $nbsp . 'гг.',

        // 3B) Липнут к следующему: ул.&nbsp;Ленина, рис.&nbsp;5, №&nbsp;7
        ' ул.'   . $nbsp,
        ' просп.'. $nbsp,
        ' пр-т'  . $nbsp,
        ' д.'    . $nbsp,
        ' кв.'   . $nbsp,
        ' рис.'  . $nbsp,
        ' табл.' . $nbsp,
        ' ст.'   . $nbsp,
        ' стр.'  . $nbsp,
        ' гл.'   . $nbsp,
        ' им.'   . $nbsp,
        ' №'     . $nbsp,

        // 4) тире: неразрывный пробел + тире + обычный пробел
        $nbsp . $mdash . ' ',
        // '&amp;',
    ];

    // Для сокращений допускаем также начало текста сразу после HTML-тега.
    foreach ($search as $index => $needle) {
        if (str_starts_with($replace[$index], ' ')) {
            $search[$index] = '~(^| )' . preg_quote(substr($needle, 1), '~') . '~u';
            $replace[$index] = '$1' . substr($replace[$index], 1);
        } else {
            $search[$index] = '~' . preg_quote($needle, '~') . '~u';
        }
    }

    $search[] = '~(?<!\.)\.{3}(?!\.)~';
    $replace[] = '…';

    // Чётные элементы — текст, нечётные — неизменяемая HTML-разметка.
    foreach ($parts as $index => $part) {
        if ($index % 2 === 0) {
            $parts[$index] = preg_replace($search, $replace, $part) ?? $part;
        }
    }

    // ── 2) Короткие союзы/предлоги ─────────────────────────────────
    //    - ' в '      → ' в&nbsp;'
    //    - 'В '       → 'В&nbsp;'
    //    - '&nbsp;в ' → '&nbsp;в&nbsp;'
    //    - '&nbsp;В ' → '&nbsp;В&nbsp;'
    //
    //    Цепочки "но с ним", "и в то же время" → "но&nbsp;с&nbsp;ним", "и&nbsp;в&nbsp;то&nbsp;же&nbsp;время".

    $shortSpecs = [
        ['а',   'А'],
        ['и',   'И'],
        ['но',  'Но'],
        ['или', 'Или'],
        ['да',  'Да'],
        ['в',   'В'],
        ['к',   'К'],
        ['с',   'С'],
        ['у',   'У'],
        ['о',   'О'],
        ['об',  'Об'],
        ['от',  'От'],
        ['по',  'По'],
        ['из',  'Из'],
        ['за',  'За'],
        ['над', 'Над'],
        ['под', 'Под'],
        ['при','При'],
        ['для','Для'],
        ['без','Без'],
        ['на', 'На'],
        ['ни', 'Ни'],
        ['не', 'Не'],
        ['во', 'Во'],
        ['со',  'Со'],
        ['ко',  'Ко'],
        ['обо', 'Обо'],
        ['безо','Безо'],
    ];

    $searchWords  = [];
    $replaceWords = [];

    foreach ($shortSpecs as [$lower, $upper]) {
        // Слово должно начинаться отдельно, а не быть окончанием «МОСКВА».
        // \K оставляет само слово нетронутым и заменяет только пробел после него.
        $searchWords[] = '~(?<![\p{L}\p{M}\p{N}_-])(?:'
            . preg_quote($lower, '~') . '|' . preg_quote($upper, '~') . ')\K ~u';
        $replaceWords[] = $nbsp;
    }

    foreach ($parts as $index => $part) {
        if ($index % 2 === 0) {
            $parts[$index] = preg_replace($searchWords, $replaceWords, $part) ?? $part;
        }
    }

    // ── 3) Частицы "же", "ли", "бы", "б" ───────────────────────────
    // NBSP СЛЕВА: "как же выйти" → "как&nbsp;же выйти"

    foreach ($parts as $index => $part) {
        if ($index % 2 === 0) {
            $parts[$index] = preg_replace(
                "/ (же\b|ли\b|бы\b|б\b|&mdash;|—|&ndash;|–)/u",
                $nbsp . '$1',
                $part
            ) ?? $part;
        }
    }

    $text = implode('', $parts);

    $text = typograph_guillemets($text);             // «ёлочки»

    return strtr($text, $codeBlocks);
}

/**
 * Шаблон: {{nobr|ТЕКСТ}}
 * Вывод:  <span class="nobr">ТЕКСТ</span>
 *
 * Можно прогонять по HTML статьи перед выводом.
 */
function tpl_nobr(string $text): string
{
    return preg_replace_callback(
        '/\{\{nobr\|(.+?)\}\}/us',
        static function ($m) {
            return '<span class="nobr">' . $m[1] . '</span>';
        },
        $text
    );
}

function obyava() {

    global $checkpermission, $csrf;

    $obfile = "DATABASE/obyava.txt";

    $br = "";
    $obstring = "";

    if(is_file($obfile)) {
        $fp = fopenOrDie($obfile, 'rb');

        try {
            if(!flock($fp, LOCK_SH)) {
                die("Не удалось заблокировать файл для чтения: $obfile.");
            }

            // Сохранение публикует объявление целиком через rename().
            // Дополнительный байт позволяет обнаружить превышение лимита парсера.
            $obstring = stream_get_contents($fp, MAX_FILE_SIZE + 1);
            if($obstring === false) {
                $obstring = "Не удалось прочитать файл: $obfile.";
            }
        } finally {
            fclose($fp); // Также снимает блокировку.
        }
    }

    if(!empty($obstring) && strlen($obstring) <= MAX_FILE_SIZE) {

        $obstring = normalize_entities_my($obstring);

        /* $obstring = str_ireplace(
            [
                // Именованные сущности
                '&lt;', '&gt;', '&quot;', '&#039;', '&apos;', '&amp;',
                
                // Десятичные числовые
                '&#60;',  // <
                '&#62;',  // >
                '&#34;',  // "
                '&#39;',  // '
                '&#38;',  // &
                
                // Шестнадцатеричные числовые
                '&#x3C;', '&#x3c;', // <
                '&#x3E;', '&#x3e;', // >
                '&#x22;',           // "
                '&#x27;',           // '
                '&#x26;'            // &
            ],
            [
                '&@lt;', '&@gt;', '&@quot;', '&@apos;', '&@apos;', '&@amp;',
                
                '&@lt;',
                '&@gt;',
                '&@quot;',
                '&@apos;',
                '&@amp;',
                
                '&@lt;', '&@lt;',
                '&@gt;', '&@gt;',
                '&@quot;',
                '&@apos;',
                '&@amp;'
            ],
            $obstring
        ); */

        $obstring = escape_amp_txtarea($obstring);

        $html = parseContentHtml($obstring);

        if($html !== false) {
            $html = replaceSemanticSpans($html);
            $obstring = $html->save();

            /* $obstring = str_ireplace(
                ['&@lt;', '&@gt;', '&@quot;', '&@apos;', '&@amp;'],
                ['&lt;',  '&gt;',  '&quot;',  '&#039;',   '&amp;'],
                $obstring
            ); */

            // $obstring = typograph_guillemets($obstring);
            $obstring = ru_nbsp_typograf($obstring);

            $obstring = "<aside id='obyava' class='clearfix' aria-label='Объявление'>$obstring</aside>";
            $br = "<br /><br />";
        } else {
            $obstring = "<hr />";
        }

    } else {

        $br = "";
        $obstring = "<hr />";
    }

    if ($checkpermission > 2) {

        $obstring .= "<div id='obyavadiv'><a href='?gobyava=1&amp;csrf=$csrf'>редактировать объявление</a></div>";

        // $obstring .= ($br ? "" : "<br /><br />");

        $br = "<br /><br />";
    }

    $obstring .= $br;

    return $obstring;
}












function remEmptyLi($textedit) {

    // Удаляем <br /> и пробелы перед списками и закрытием li
    $textedit = preg_replace(
        '~(?:[\p{Zs}\s]*<br\s*/?>[\p{Zs}\s]*)+(<ul\b|<ol\b|</li>)~ui',
                             '$1',
                             $textedit
    );

    $textedit = preg_replace(
        '~(?:[\p{Zs}\s])+(<ul\b|<ol\b|</li>)~ui',
                             '$1',
                             $textedit
    );

    // Удаляем пустые li
    $textedit = preg_replace(
        '~<li\b[^>]*>(?:[\p{Zs}\s]|<br\s*/?>)*</li>~ui',
                             '',
                             $textedit
    );

    // Удаляем пустые ul/ol
    $textedit = preg_replace(
        '~<(ul|ol)\b[^>]*>(?:[\p{Zs}\s]|<br\s*/?>)*</\1>~ui',
                             '',
                             $textedit
    );

    return $textedit;
}












function validateHex40(string $hex): void {

    if(strlen($hex) !== 40 || preg_match('/[^a-f0-9]/', $hex)) {
        die('PANIC: invalid hex');
    }
}










function concater(string $fname1, string $fname2, int $pos, bool $failOnError = true): bool
{
    if(trim($fname1) === '' || trim($fname2) === '') {
        if($failOnError) die('<h1>CONCATER PANIC :: empty filename</h1>');
        return false;
    }

    // Shell наследует рабочую папку. Относительные пути не зависят от кодировки её имени.
    $fname1 = './' . ltrim($fname1, '/');
    $fname2 = './' . ltrim($fname2, '/');
    $new = $fname1 . '.tmp';

    $cleanup = static function() use ($new, $fname1, $fname2): void {
        @unlink($new);    // промежуточный .tmp
        @unlink($fname1); // временный файл-приёмник
        @unlink($fname2); // временный файл-источник хвоста
    };

    $fail = static function(string $msg) use ($cleanup, $failOnError): bool {
        $cleanup();
        if($failOnError) {
            die('<h1>CONCATER PANIC :: ' . htmlspecialchars($msg, ENT_QUOTES | ENT_HTML401, 'UTF-8') . '</h1>');
        }
        return false;
    };

    if($pos < 0) {
        return $fail('bad byte position');
    }

    if(!is_file($fname1) || !is_readable($fname1)) {
        return $fail('fname1 is not readable');
    }

    if(!is_file($fname2) || !is_readable($fname2)) {
        return $fail('fname2 is not readable');
    }

    if(!is_writable(dirname($fname1))) {
        return $fail('target directory is not writable');
    }

    if(is_file($new)) {
        @unlink($new);
    }

    /*
     * $pos — 0-based байтовая позиция.
     *
     * $pos = 0              => взять $fname2 с самого начала
     * $pos = 100            => взять $fname2 со 101-го байта
     * $pos >= filesize(...) => tail даст пустой хвост, и это нормально
     *
     * POSIX/BSD/GNU tail -c +N считает с 1, поэтому +1.
     */
    $tailStart = $pos + 1;

    $cmd =
    '{ command -p cat -- ' . escapeshellarg($fname1) .
    ' && command -p tail -c +' . (int)$tailStart . ' -- ' . escapeshellarg($fname2) .
    '; } > ' . escapeshellarg($new);

    $shellOutput = [];

    exec($cmd, $shellOutput, $exitCode);

    if($exitCode !== 0 || !is_file($new)) {
        return $fail('cat/tail failed');
    }

    if(!@rename($new, $fname1)) {
        return $fail('rename failed');
    }

    return true;
}













function catTailAvailable(): bool
{
    static $cached = null;

    if($cached !== null) {
        return $cached;
    }

    if(!function_exists('exec')) {
        return $cached = false;
    }

    if(PHP_OS_FAMILY === 'Windows') {
        return $cached = false;
    }

    $shellOutput = [];
    $exitCode = 1;

    exec(
        'command -p -v cat >/dev/null 2>&1'
        . ' && command -p -v tail >/dev/null 2>&1',
        $shellOutput,
        $exitCode
    );

    return $cached = ($exitCode === 0);
}













/*
function gnuCatTailAvailable(): bool
{
    static $cached = null;

    if($cached !== null) {
        return $cached;
    }

    if(!function_exists('exec')) {
        return $cached = false;
    }

    if(PHP_OS_FAMILY === 'Windows') {
        return $cached = false;
    }

    $shellOutput = [];
    $exitCode = 1;

    exec(
        '/usr/bin/cat --version >/dev/null 2>&1 && /usr/bin/tail --version >/dev/null 2>&1',
        $shellOutput,
        $exitCode
    );

    return $cached = ($exitCode === 0);
}
*/











function sha512FoldXor(string $text): string
{
    // SHA-512: 128 шестнадцатеричных символов
    $hash = hash('sha512', $text);
    
    // Две половины по 64 символа — по 256 бит
    $firstPart  = substr($hash, 0, 64);
    $secondPart = substr($hash, 64, 64);
    
    // Переворачиваем вторую половину как строку
    $secondPart = strrev($secondPart);
    
    // Переводим обе половины в бинарный вид и выполняем XOR
    $result = hex2bin($firstPart) ^ hex2bin($secondPart);
    
    // Бинарный результат преобразуем обратно в hex
    $result = bin2hex($result);

    // Возвращаем 256-битный результат как 78 dec-символа
    return str_pad(
        gmp_strval(gmp_init($result, 16), 10),
                   78,
                   '0',
                   STR_PAD_LEFT
    );
}







function shuffleString(string $text, string $seed): string
{
    require_once 'SYSTEM/PHPLIB/fisher-yates-seeded-shuffle/seeded.shuffle.class.php';
    
    if($seed === '' || preg_match('/\A[0-9]+\z/', $seed) !== 1) {
        throw new InvalidArgumentException(
            'Seed должен быть непустой строкой из цифр.'
        );
    }
    
    if($text === '') {
        return '';
    }
    
    return seeded_shuffle::shuffle($text, $seed);
}












function extractKwd(string $title): string
{
    if(preg_match('/ \(([^()]*)\)\z/u', $title, $matches) !== 1) {
        return '';
    }

    $tags = preg_split(
        '/\s*,\s*/u',
        trim($matches[1]),
        -1,
        PREG_SPLIT_NO_EMPTY
    );

    if($tags === false || $tags === []) {
        return '';
    }

    $tags = array_map(
        static function(string $tag): string {
            $tag = html_entity_decode(
                $tag,
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );

            $tag = mb_strtolower($tag, 'UTF-8');

            // Оглавление сохраняет числовую сущность апострофа.
            return htmlspecialchars(
                $tag,
                ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401,
                'UTF-8',
                true
            );
        },
        $tags
    );

    return ' (<span class="tag" itemprop="keywords">' . join('</span>, <span class="tag" itemprop="keywords">', $tags) . '</span>)';
}












function extractKwd2(string $title): string
{
    if(preg_match('/ \(([^()]*)\)\z/u', $title, $matches) !== 1) {
        return '';
    }

    $tags = preg_split(
        '/\s*,\s*/u',
        trim($matches[1]),
        -1,
        PREG_SPLIT_NO_EMPTY
    );

    if($tags === false || $tags === []) {
        return '';
    }

    $tags = array_map(
        static function(string $tag): string {
            $tag = html_entity_decode(
                $tag,
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );

            $tag = mb_strtolower($tag, 'UTF-8');

            return htmlspecialchars(
                $tag,
                ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
                'UTF-8',
                true
            );
        },
        $tags
    );

    return ' (<span class="tag">' . join('</span>, <span class="tag">', $tags) . '</span>)';
}














function removeKwd(string $title): string
{
    $title2 = $title;
    $count = 0;

    $result = preg_replace(
        '/ \([^()]*\)\z/u',
        '',
        $title2,
        1,
        $count
    );

    if($result === null || $count === 0) {
        return $title;
    }

    return $result;
}

