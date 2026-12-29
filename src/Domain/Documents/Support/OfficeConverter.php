<?php

namespace Domain\Documents\Support;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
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

        // LibreOffice expects a file URI, including the third slash for Windows drives.
        $profilePath = str_replace('\\', '/', $work.'/profile');
        $profileUri = 'file://'.(str_starts_with($profilePath, '/') ? '' : '/')
            .str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($profilePath));

        $timeout = max(1.0, (float) config('services.libreoffice.timeout', 120));
        $previousLimit = (int) ini_get('max_execution_time');
        // En Windows la espera del proceso cuenta dentro del límite de PHP.
        // Mantener un límite finito suficiente para devolver un error controlado.
        $extended = $previousLimit > 0 && $previousLimit < $timeout + 15;
        if ($extended) {
            set_time_limit((int) ceil($timeout) + 15);
        }

        try {
            $process = new Process([
                (string) config('services.libreoffice.binary'),
                '-env:UserInstallation='.$profileUri,
                '--headless',
                '--norestore',
                '--convert-to', 'pdf',
                '--outdir', $work,
                realpath($input) ?: $input,
            ]);
            // La conversión sin interfaz no necesita inicializar OpenCL/GPU.
            $process->setWorkingDirectory($work);
            $process->setEnv(['SAL_DISABLE_OPENCL' => '1', 'TMP' => $work, 'TEMP' => $work, 'TMPDIR' => $work]);
            $process->setTimeout($timeout);
            $process->run();

            $pdf = $work.'/documento.pdf';
            if (! $process->isSuccessful() || ! is_file($pdf)) {
                Log::warning('Conversión de documento a PDF fallida.', [
                    'binary' => config('services.libreoffice.binary'),
                    'exit_code' => $process->getExitCode(),
                    'stderr' => mb_substr($process->getErrorOutput(), 0, 1500),
                    'stdout' => mb_substr($process->getOutput(), 0, 1500),
                ]);
                throw new RuntimeException(
                    'LibreOffice no pudo generar el PDF. Revise que esté instalado (LIBREOFFICE_BIN).'
                );
            }

            return (string) file_get_contents($pdf);
        } catch (ProcessTimedOutException $e) {
            throw new RuntimeException('La conversión a PDF tardó más de lo permitido. El documento está guardado; vuelva a intentar descargarlo.', 0, $e);
        } finally {
            $this->removeDir($work);
            if ($extended) {
                set_time_limit($previousLimit);
            }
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
