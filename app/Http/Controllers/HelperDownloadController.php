<?php

namespace App\Http\Controllers;

use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

class HelperDownloadController extends Controller
{
    private const FOLDER = 'rivo-office-helper';

    public function __invoke(): Response
    {
        $helper = base_path('helper');
        $tmp = tempnam(sys_get_temp_dir(), 'rvo');

        try {
            $this->build($tmp, $helper);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }

        return (new BinaryFileResponse($tmp))
            ->setContentDisposition('attachment', 'rivo-office-helper.zip')
            ->deleteFileAfterSend(true);
    }

    private function build(string $tmp, string $helper): void
    {
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not build the helper zip.');
        }

        foreach (['rivo_helper.py', 'rivo_local.py', 'rivo_usage.py', 'rivo_statusline.py', 'install.sh'] as $file) {
            $this->add($zip, "$helper/$file", self::FOLDER."/$file");
        }
        $zip->setExternalAttributesName(self::FOLDER.'/install.sh', ZipArchive::OPSYS_UNIX, 0100755 << 16);

        $local = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator("$helper/local", \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($local as $path) {
            $relative = substr($path->getPathname(), strlen($helper) + 1);
            if (! $path->isFile() || $this->excluded($relative)) {
                continue;
            }
            $this->add($zip, $path->getPathname(), self::FOLDER.'/'.$relative);
        }

        if (! $zip->addFromString(self::FOLDER.'/config.json', json_encode(['hub' => config('app.url')], JSON_UNESCAPED_SLASHES)."\n")) {
            throw new RuntimeException('Could not add config.json to the helper zip.');
        }
        if (! $zip->close()) {
            throw new RuntimeException('Could not write the helper zip.');
        }
    }

    private function add(ZipArchive $zip, string $file, string $name): void
    {
        if (! $zip->addFile($file, $name)) {
            throw new RuntimeException("Could not add $name to the helper zip.");
        }
    }

    /** Caches, editor droppings and dotfiles never ship. */
    private function excluded(string $relative): bool
    {
        foreach (explode('/', $relative) as $part) {
            if (str_starts_with($part, '.') || $part === '__pycache__') {
                return true;
            }
        }

        return str_ends_with($relative, '.pyc');
    }
}
