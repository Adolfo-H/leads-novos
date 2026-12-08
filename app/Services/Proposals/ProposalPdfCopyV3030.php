<?php

namespace App\Services\Proposals;

use RuntimeException;

/** Safe, non-overwriting copy to the explicitly mounted Windows directory. */
final class ProposalPdfCopyV3030
{
    public static function segment(string $value, int $limit = 140): string
    {
        // Windows/OneDrive forbidden characters, control characters and invisible path delimiters.
        $value = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        $value = trim($value, " .\t\n\r\0\x0B");
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $result = '';
        foreach ($chars as $char) {
            if (strlen($result.$char) > $limit) {
                break;
            }
            $result .= $char;
        }
        $result = rtrim($result, ' .');
        if ($result === '') {
            throw new RuntimeException('Nome da empresa ou documento inválido para o OneDrive.');
        }
        if (preg_match('/^(CON|PRN|AUX|NUL|COM[0-9¹²³]|LPT[0-9¹²³]|CONIN\$|CONOUT\$)(\.|$)/iu', $result) === 1 || strcasecmp($result, '.lock') === 0 || strcasecmp($result, 'desktop.ini') === 0 || strcasecmp($result, '_vti_') === 0) {
            $result = '_'.$result;
        }

        return $result;
    }

    public static function folder(string $root, string $company): string
    {
        $base = realpath($root);
        if ($base === false || ! is_dir($base) || ! is_writable($base)) {
            throw new RuntimeException('Pasta OneDrive não montada ou sem permissão de gravação.');
        }
        $path = $base.DIRECTORY_SEPARATOR.self::segment($company);
        if (is_link($path)) {
            throw new RuntimeException('Pasta da empresa é um vínculo simbólico; cópia bloqueada.');
        }
        if (! is_dir($path) && ! @mkdir($path, 0775) && ! is_dir($path)) {
            throw new RuntimeException('Não foi possível criar a pasta da empresa no OneDrive.');
        }

        return self::resolveCompanyFolder($path, $base);
    }

    // EC_PHPSTAN_V3030B: recheck the filesystem after mkdir, independently of the initial check.
    private static function resolveCompanyFolder(string $path, string $base): string
    {
        clearstatcache(true, $path);
        $resolved = realpath($path);
        if (is_link($path) || $resolved === false || dirname($resolved) !== $base || ! is_dir($resolved) || ! is_writable($resolved)) {
            throw new RuntimeException('Pasta da empresa inválida ou sem acesso.');
        }

        return $resolved;
    }

    /** Validate and normalize the name without touching the destination filesystem. */
    public static function pdfStem(string $originalName): string
    {
        if (str_contains($originalName, '/') || str_contains($originalName, '\\') || ! str_ends_with(strtolower($originalName), '.pdf')) {
            throw new RuntimeException('Nome do PDF inválido.');
        }

        return self::segment(substr($originalName, 0, -4), 145);
    }

    /** @return array{file:string, created:bool} */
    public static function put(string $folder, string $originalName, string $bytes, string $sha): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $sha) || ! hash_equals($sha, hash('sha256', $bytes)) || ! str_starts_with($bytes, '%PDF-')) {
            throw new RuntimeException('PDF original não passou na conferência de integridade.');
        }
        $stem = self::pdfStem($originalName);
        // Never overwrite an existing PDF. A different content with the same name receives a stable hash suffix.
        foreach ([$stem.'.pdf', $stem.'__'.substr($sha, 0, 16).'.pdf'] as $name) {
            $target = $folder.DIRECTORY_SEPARATOR.$name;
            clearstatcache(true, $target);
            if (is_link($target)) {
                throw new RuntimeException('Destino contém vínculo simbólico; cópia bloqueada.');
            }
            if (file_exists($target)) {
                if (is_file($target) && @hash_file('sha256', $target) === $sha) {
                    return ['file' => $name, 'created' => false];
                }

                continue;
            }
            // Exclusive create also protects against races with other processes/OneDrive.
            $handle = @fopen($target, 'xb');
            if ($handle === false) {
                clearstatcache(true, $target);
                if (is_link($target)) {
                    throw new RuntimeException('Destino contém vínculo simbólico; cópia bloqueada.');
                }
                if (is_file($target) && @hash_file('sha256', $target) === $sha) {
                    return ['file' => $name, 'created' => false];
                }
                throw new RuntimeException('Não foi possível criar o PDF sem sobrescrever arquivos. Tente novamente.');
            }
            $ok = false;
            try {
                $size = strlen($bytes);
                $offset = 0;
                while ($offset < $size) {
                    $written = @fwrite($handle, substr($bytes, $offset, 1048576));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Falha de gravação no OneDrive.');
                    }
                    $offset += $written;
                }
                if (! @fflush($handle)) {
                    throw new RuntimeException('Falha ao finalizar a gravação.');
                }
                $ok = true;
            } finally {
                fclose($handle);
                if (! $ok) {
                    @unlink($target);
                }
            }
            if (@hash_file('sha256', $target) !== $sha) {
                // Keep unexpected content intact instead of deleting a file potentially changed externally.
                throw new RuntimeException('Cópia gravada, mas o SHA-256 não conferiu; verifique o arquivo no OneDrive.');
            }

            return ['file' => $name, 'created' => true];
        }
        throw new RuntimeException('Já existem dois arquivos com conteúdo diferente para este nome; cópia bloqueada.');
    }
}
