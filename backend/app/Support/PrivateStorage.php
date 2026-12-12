<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Acesso centralizado ao disco privado (logo, fotos, comprovantes e exportações).
 * Os caminhos persistidos continuam relativos e incluem seus prefixos existentes por organização.
 */
final class PrivateStorage
{
    public static function diskName(): string
    {
        return (string) config('filesystems.private_disk', 'local');
    }

    public static function disk(): FilesystemAdapter
    {
        try {
            return Storage::disk(self::diskName());
        } catch (Throwable) {
            throw new BusinessRuleException('storage_unavailable', 'O armazenamento de arquivos está temporariamente indisponível. Tente novamente.', 503);
        }
    }

    /** Falha fechada: nunca confirma uma gravação que o adapter não conseguiu concluir. */
    public static function put(string $path, mixed $contents): void
    {
        try {
            if (! self::disk()->put($path, $contents)) {
                throw new BusinessRuleException('storage_unavailable', 'O armazenamento de arquivos está temporariamente indisponível. Tente novamente.', 503);
            }
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (Throwable) {
            throw new BusinessRuleException('storage_unavailable', 'O armazenamento de arquivos está temporariamente indisponível. Tente novamente.', 503);
        }
    }

    public static function putFileAs(string $directory, UploadedFile $file, string $name): string
    {
        try {
            $path = self::disk()->putFileAs($directory, $file, $name);
            if (! is_string($path) || $path === '') {
                throw new BusinessRuleException('storage_unavailable', 'O armazenamento de arquivos está temporariamente indisponível. Tente novamente.', 503);
            }

            return $path;
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (Throwable) {
            throw new BusinessRuleException('storage_unavailable', 'O armazenamento de arquivos está temporariamente indisponível. Tente novamente.', 503);
        }
    }
}
