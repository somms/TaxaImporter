<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Import;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Writable scratch space for checklist downloads when BVImporter is mounted read-only.
 */
final class DownloadWorkspace
{
    public static function create(string $prefix): string
    {
        $base = self::writableBase();
        $dir = $base . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("No se pudo crear el directorio temporal: {$dir}");
        }

        return $dir;
    }

    /**
     * Stream a remote file to disk (avoids loading large ZIPs into memory).
     */
    public static function downloadToFile(string $url, string $destPath): void
    {
        $context = stream_context_create([
            'http' => [
                'follow_location' => 1,
                'timeout' => 600,
                'user_agent' => 'TaxaImporter/1.0',
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            throw new RuntimeException("Error descargando: {$url}");
        }

        $out = fopen($destPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Error creando fichero destino: {$destPath}");
        }

        $copied = stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if ($copied === false || $copied === 0) {
            @unlink($destPath);
            throw new RuntimeException("Error escribiendo la descarga en: {$destPath}");
        }
    }

    public static function writableBase(): string
    {
        $candidates = [];

        foreach (['WORKDIR_ROOT', 'TAXAIMPORTER_WORKDIR'] as $envName) {
            $workdir = getenv($envName);
            if (is_string($workdir) && $workdir !== '') {
                $candidates[] = rtrim($workdir, '/\\') . DIRECTORY_SEPARATOR . 'downloads';
            }
        }

        $candidates[] = sys_get_temp_dir();

        foreach ($candidates as $candidate) {
            if (!is_dir($candidate) && !@mkdir($candidate, 0777, true) && !is_dir($candidate)) {
                continue;
            }
            if (is_writable($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('No hay directorio escribible para descargas temporales.');
    }

    /**
     * Point PHP/OpenSpout temp files at a spacious volume (container /tmp is often a tiny tmpfs).
     */
    public static function useSpaciousTempDir(?string $preferred = null): string
    {
        $dir = $preferred;
        if ($dir === null || $dir === '') {
            $base = self::writableBase();
            $dir = dirname($base) . DIRECTORY_SEPARATOR . 'tmp';
            // writableBase may already be sys_get_temp_dir(); keep a subfolder then.
            if ($base === sys_get_temp_dir() || !str_contains($base, 'downloads')) {
                $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'taxa-importer-tmp';
            }
        }

        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("No se pudo crear el directorio temporal PHP: {$dir}");
        }
        if (!is_writable($dir)) {
            throw new RuntimeException("El directorio temporal PHP no es escribible: {$dir}");
        }

        putenv('TMPDIR=' . $dir);
        putenv('TMP=' . $dir);
        putenv('TEMP=' . $dir);
        $_ENV['TMPDIR'] = $dir;
        $_ENV['TMP'] = $dir;
        $_ENV['TEMP'] = $dir;

        return $dir;
    }

    public static function extractZip(string $zipFile, string $targetDir): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException("No se pudo abrir el ZIP: {$zipFile}");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false || self::shouldSkipZipEntry($name)) {
                    continue;
                }

                $dest = self::safeJoin($targetDir, $name);
                if (str_ends_with(str_replace('\\', '/', $name), '/')) {
                    if (!is_dir($dest) && !mkdir($dest, 0777, true) && !is_dir($dest)) {
                        throw new RuntimeException("No se pudo crear el directorio: {$dest}");
                    }
                    continue;
                }

                $parent = dirname($dest);
                if (!is_dir($parent) && !mkdir($parent, 0777, true) && !is_dir($parent)) {
                    throw new RuntimeException("No se pudo crear el directorio: {$parent}");
                }

                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException("No se pudo leer la entrada ZIP: {$name}");
                }

                $out = fopen($dest, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException("No se pudo escribir: {$dest}");
                }

                stream_copy_to_stream($stream, $out);
                fclose($out);
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<string>
     */
    public static function findFiles(string $dir, string $pattern): array
    {
        $matches = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $flags = defined('FNM_CASEFOLD') ? FNM_CASEFOLD : 0;
            if (fnmatch($pattern, $file->getFilename(), $flags)) {
                $matches[] = $file->getPathname();
            }
        }

        sort($matches, SORT_STRING);

        return $matches;
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($dir);
    }

    private static function shouldSkipZipEntry(string $name): bool
    {
        $normalized = str_replace('\\', '/', $name);
        if ($normalized === '__MACOSX' || str_starts_with($normalized, '__MACOSX/')) {
            return true;
        }

        return str_starts_with(basename($normalized), '._');
    }

    private static function safeJoin(string $base, string $entry): string
    {
        $normalized = str_replace('\\', '/', $entry);
        $parts = [];
        foreach (explode('/', $normalized) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new RuntimeException("Entrada ZIP insegura: {$entry}");
            }
            $parts[] = $part;
        }

        return $base . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }
}
