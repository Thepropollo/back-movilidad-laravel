<?php

namespace Domain\Documents\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Convierte un documento de oficina (.xlsx, .docx) a PDF con LibreOffice en modo
 * headless. El perfil de usuario va en un directorio temporal propio para que
 * conversiones simultáneas no se bloqueen entre sí.
 */
final class OfficeConverter
{
    public function toPdf(string $binary, string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));
        if (! in_array($extension, ['xlsx', 'docx'], true)) {
            throw new RuntimeException('Formato no convertible a PDF: '.$extension);
        }

        $work = sys_get_temp_dir().'/office-'.bin2hex(random_bytes(8));
        mkdir($work.'/profile', 0700, true);
        $input = $work.'/documento.'.$extension;
        file_put_contents($input, $binary);

        try {
            $process = new Process([
                (string) config('services.libreoffice.binary'),
                '-env:UserInstallation=file://'.$work.'/profile',
                '--headless',
                '--norestore',
                '--convert-to', 'pdf',
                '--outdir', $work,
                $input,
            ]);
            $process->setTimeout((float) config('services.libreoffice.timeout', 120));
            $process->run();

            $pdf = $work.'/documento.pdf';
            if (! $process->isSuccessful() || ! is_file($pdf)) {
                throw new RuntimeException(
                    'LibreOffice no pudo generar el PDF. Revise que esté instalado (LIBREOFFICE_BIN).'
                );
            }

            return (string) file_get_contents($pdf);
        } finally {
            $this->removeDir($work);
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (glob($dir.'/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDir($entry) : @unlink($entry);
        }
        foreach (glob($dir.'/.[!.]*') ?: [] as $hidden) {
            @unlink($hidden);
        }
        @rmdir($dir);
    }
}
