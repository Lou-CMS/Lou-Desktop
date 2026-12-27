<?php

declare(strict_types=1);

namespace LouDesktop\Mcp;

use LouDesktop\DesktopException;
use LouDesktop\Files;

/**
 * The one-click add-on for Claude Desktop: an .mcpb file (a zip with manifest.json). It holds no copy of Lou Desktop,
 * only the path of the one that made it and a few lines of JavaScript that start it (Claude Desktop brings Node.js).
 */
final class Addon
{
    public static function write(string $program, string $version, string $file): void
    {
        $manifest = [
            'manifest_version' => '0.3',
            'name' => 'lou-desktop',
            'display_name' => 'Lou Desktop',
            'version' => $version,
            'description' => 'Work on the website you have open in Lou Desktop. Changes wait on the Publish page until you publish them.',
            'author' => ['name' => 'Bence Fodor', 'url' => 'https://lou.fodi.be'],
            'homepage' => 'https://lou.fodi.be',
            'license' => 'MIT',
            'icon' => 'icon.png',
            'server' => ['type' => 'node', 'entry_point' => 'server.js', 'mcp_config' => ['command' => 'node', 'args' => ['${__dirname}/server.js', $program]]],
            'tools_generated' => true,
            'compatibility' => ['platforms' => ['darwin', 'win32', 'linux']],
        ];
        Files::ensureDir(dirname($file));
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new DesktopException("Cannot write $file");
        }
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        foreach (['server.js', 'icon.png'] as $f) {
            $zip->addFile(__DIR__ . "/addon/$f", $f);
        }
        if (!$zip->close()) {
            @unlink($tmp);
            throw new DesktopException("Cannot write $file. Is the disk full?");
        }
        Files::replace($tmp, $file);
    }
}
