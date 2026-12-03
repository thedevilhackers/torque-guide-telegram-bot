<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Call recordings made by MagnusBilling (Asterisk MixMonitor), read from the MagnusBilling server's disk:
 * /var/spool/asterisk/monitor/<username>/<sip>-<number>.<uniqueid>.<gsm|wav|WAV>
 * The call record (pkg_cdr.uniqueid) says which file belongs to which call, as in MagnusBilling's own download.
 *
 * Files are only read. For Telegram they are turned into a small MP3 when ffmpeg is installed; otherwise the
 * file is sent as it is (a WAV plays on phones, GSM needs a player such as VLC).
 */
final class Recordings
{
    public const DEFAULT_DIR = '/var/spool/asterisk/monitor';

    /** Telegram bots may upload up to 50 MB. */
    public const TELEGRAM_MAX_BYTES = 49 * 1024 * 1024;

    /** @var string */
    private $dir;

    /** @var string|null ffmpeg path from config ('' = never convert), null = look for it */
    private $ffmpeg;

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
        $magnus = (array) ($app->config['magnus'] ?? []);
        $this->dir = rtrim((string) ($magnus['recordings_dir'] ?? self::DEFAULT_DIR), '/');
        $this->ffmpeg = array_key_exists('ffmpeg', $magnus) ? (string) $magnus['ffmpeg'] : null;
    }

    /**
     * The recordings of one customer's calls.
     *
     * @param list<string> $uniqueids pkg_cdr.uniqueid of the calls
     * @return array<string,string> uniqueid => file path, for the calls that have a recording
     */
    public function find(string $username, array $uniqueids): array
    {
        $wanted = [];
        foreach ($uniqueids as $uniqueid) {
            $uniqueid = trim((string) $uniqueid);
            if (preg_match('/^[A-Za-z0-9_-]{0,40}\d+\.\d+$/', $uniqueid)) {
                $wanted[$uniqueid] = '.' . $uniqueid . '.';
            }
        }
        $dir = $this->dir . '/' . $username;
        if ($wanted === [] || !self::safeName($username) || !is_dir($dir)) {
            return [];
        }
        $handle = @opendir($dir);
        if ($handle === false) {
            return [];
        }
        $files = [];
        while (($file = readdir($handle)) !== false) {
            foreach ($wanted as $uniqueid => $needle) {
                if (strpos($file, $needle) !== false) {
                    $files[$uniqueid][] = $file;
                }
            }
        }
        closedir($handle);

        $found = [];
        foreach ($files as $uniqueid => $names) {
            sort($names);
            foreach ($names as $name) {
                $path = $dir . '/' . $name;
                if (is_file($path) && is_readable($path) && (int) filesize($path) > 0) {
                    $found[$uniqueid] = $path;
                    break;
                }
            }
        }

        return $found;
    }

    /** The ffmpeg program used to make MP3s, or null if there is none. */
    public function converter(): ?string
    {
        if ($this->ffmpeg !== null) {
            return $this->ffmpeg !== '' && is_executable($this->ffmpeg) ? $this->ffmpeg : null;
        }
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The recording ready to send: an MP3 in a temporary file (delete it after sending), or the original file.
     *
     * @return array{path:string, mp3:bool, temporary:bool, plays:bool}
     *         plays: whether phones play it without an extra app (MP3, or a plain WAV)
     */
    public function forTelegram(string $path): array
    {
        $ffmpeg = $this->converter();
        if ($ffmpeg !== null && function_exists('exec')) {
            $out = tempnam(sys_get_temp_dir(), 'rec');
            if ($out !== false) {
                $command = escapeshellarg($ffmpeg) . ' -nostdin -hide_banner -loglevel error -y -i ' . escapeshellarg($path)
                    . ' -vn -ac 1 -codec:a libmp3lame -b:a 32k -f mp3 ' . escapeshellarg($out) . ' 2>&1';
                $output = [];
                $code = 1;
                @exec($command, $output, $code);
                clearstatcache(true, $out);
                if ($code === 0 && (int) @filesize($out) > 0) {
                    return ['path' => $out, 'mp3' => true, 'temporary' => true, 'plays' => true];
                }
                @unlink($out);
                $this->app->log('warning', 'Recording could not be converted to MP3', ['file' => basename($path), 'error' => implode(' ', array_slice($output, 0, 3))]);
            }
        }

        return ['path' => $path, 'mp3' => false, 'temporary' => false, 'plays' => self::isPlainWav($path)];
    }

    /** True for an uncompressed (PCM) WAV file. GSM-in-WAV ("wav49") is not. */
    public static function isPlainWav(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $header = (string) fread($handle, 22);
        fclose($handle);

        return strlen($header) === 22 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WAVE'
            && unpack('v', substr($header, 20, 2))[1] === 1;
    }

    /** A MagnusBilling username that is safe as a folder name. */
    public static function safeName(string $username): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9_.@+-]{0,63}$/', $username) && strpos($username, '..') === false;
    }
}
