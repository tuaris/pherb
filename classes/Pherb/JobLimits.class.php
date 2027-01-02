<?php
namespace Pherb;

use Enchilada\Config\IniConfig;

/**
 * JobLimits: The files and addresses that a job may use.
 *
 * Worker folders can be on another host, so they are compared as text. Only the audio folder
 * is known to be here, and there links are followed.
 */
final class JobLimits
{
    public const DEFAULT_MODELS_PATH = '/models/whisper';

    /**
     * @param string[] $deliveryFolders Folders that results may be copied to
     * @param string[] $callbackHosts   "host", "host:port", "*.domain" or "*" for any
     */
    public function __construct(
        private readonly string $audioPath,
        private readonly string $modelsPath,
        private readonly array $deliveryFolders,
        private readonly array $callbackHosts,
    ) {
    }

    public static function fromSettings(string $audioPath, ?IniConfig $settings): self
    {
        $list = fn (string $text) => array_values(array_filter(array_map('trim', explode(',', $text)), fn ($item) => $item !== ''));
        $read = fn (string $variable, string $section, string $key) =>
            getenv($variable) ?: ($settings ? $settings->getString($section, $key, '') : '');
        return new self(
            $audioPath,
            self::modelsPath($settings),
            $list($read('PHERB_DELIVERY_FOLDERS', 'delivery', 'folders')),
            array_map('strtolower', $list($read('PHERB_CALLBACK_HOSTS', 'callbacks', 'hosts'))),
        );
    }

    /** The folder with the Whisper models, as the whisper worker sees it. */
    public static function modelsPath(?IniConfig $settings): string
    {
        return getenv('PHERB_MODELS_PATH')
            ?: ($settings ? $settings->getString('storage', 'models_path', self::DEFAULT_MODELS_PATH) : self::DEFAULT_MODELS_PATH);
    }

    /**
     * Why a job may not run, or null if it may.
     *
     * @param array $inputs Files in the audio folder by input name
     */
    public function problem(array $inputs, array $options, mixed $callbackUrl): ?string
    {
        foreach ($inputs as $name => $file) {
            $problem = $this->inputProblem($name, $file);
            if ($problem !== null) {
                return $problem;
            }
        }
        return $this->modelsProblem($options['models_dir'] ?? null)
            ?? $this->deliveryProblem($options['delivery'] ?? null)
            ?? $this->callbackProblem($callbackUrl);
    }

    private function inputProblem(string $name, mixed $input): ?string
    {
        $problem = "Invalid {$name}: name a file in the audio folder";
        if (!is_string($input) || str_contains($input, "\0")) {
            return $problem;
        }
        $base = realpath($this->audioPath);
        if ($base === false) {
            return $problem;
        }
        $file = realpath($this->audioPath . '/' . ltrim($input, '/'));
        // A file that does not exist is reported as such elsewhere
        $outside = $file === false ? self::climbs($input) : !self::isInside($file, [$base]) || !is_file($file);
        return $outside ? $problem : null;
    }

    private function modelsProblem(mixed $folder): ?string
    {
        if ($folder === null || (is_string($folder) && rtrim($folder, '/') === rtrim($this->modelsPath, '/'))) {
            return null;
        }
        return is_string($folder) && self::isInside($folder, [$this->modelsPath])
            ? null : 'Invalid models_dir: use the models folder of this server or a folder in it';
    }

    private function deliveryProblem(mixed $delivery): ?string
    {
        if ($delivery === null || $delivery === []) {
            return null;
        }
        $method = is_array($delivery) ? ($delivery['method'] ?? null) : null;
        if (!in_array($method, ['noop', 'copy'], true)) {
            return "Invalid delivery: use the method 'copy' or 'noop'";
        }
        $targets = array_filter([$delivery['url'] ?? null, $delivery['path'] ?? null], fn ($target) => $target !== null);
        if ($method === 'copy' && count($targets) !== 1) {
            return "Invalid delivery: name one file as 'path'";
        }
        foreach ($targets as $target) {
            if (!is_string($target) || !self::isInside($target, $this->deliveryFolders)) {
                return 'Invalid delivery: the path is in no folder that the settings of this server allow';
            }
        }
        return null;
    }

    private function callbackProblem(mixed $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        // Characters that programs read in different ways are refused
        $parts = is_string($url) && preg_match('~^https?://[a-z0-9.:\[\]-]+([/?][\x21-\x5B\x5D-\x7E]*)?$~iD', $url) ? parse_url($url) : false;
        if (!isset($parts['host'])) {
            return 'Invalid callback_url: use an address such as https://host/path';
        }
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        foreach ($this->callbackHosts as $allowed) {
            if ($allowed === '*' || $allowed === $host || $allowed === "{$host}:{$port}"
                || (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1)))) {
                return null;
            }
        }
        return "Invalid callback_url: the settings of this server do not allow {$host}";
    }

    /** Whether a path names something in one of the folders, without following links. */
    private static function isInside(string $path, array $folders): bool
    {
        if (self::climbs($path)) {
            return false;
        }
        foreach ($folders as $folder) {
            $folder = rtrim($folder, '/') . '/';
            if (str_starts_with($path, $folder) && trim(substr($path, strlen($folder)), '/') !== '') {
                return true;
            }
        }
        return false;
    }

    private static function climbs(string $path): bool
    {
        return str_contains($path, "\0") || in_array('..', explode('/', $path), true);
    }
}
