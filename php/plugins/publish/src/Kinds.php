<?php

declare(strict_types=1);

namespace LouLocal\Publish;

/** How each kind of target looks on the Publish page: a short name, a hint and an icon. */
final class Kinds
{
    /** type (Deploy\Targets::TYPES) => [name, hint, icon], in the order the page offers them */
    public const ALL = [
        'ftp'        => ['FTP', 'Most web hosts', 'server'],
        'sftp'       => ['SFTP', 'Web hosts with SSH', 'server'],
        'github'     => ['GitHub Pages', 'From a repository', 'branch'],
        'gitlab'     => ['GitLab Pages', 'From a project', 'branch'],
        'netlify'    => ['Netlify', 'With a token', 'cloud'],
        'cloudflare' => ['Cloudflare Pages', 'With a token', 'cloud'],
        'folder'     => ['Folder', 'Plain files on this computer', 'folder'],
        'zip'        => ['Zip file', 'To upload yourself', 'zip'],
    ];

    private const ICONS = [
        'server' => '<rect x="3" y="4" width="18" height="7" rx="1.5"/><rect x="3" y="13" width="18" height="7" rx="1.5"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'folder' => '<path d="M3 6.5A1.5 1.5 0 0 1 4.5 5H9l2 2.5h8.5A1.5 1.5 0 0 1 21 9v8.5a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 17.5z"/>',
        'zip'    => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5M10 6v2M10 10v2M10 14v3"/>',
        'branch' => '<circle cx="7" cy="5" r="2"/><circle cx="7" cy="19" r="2"/><circle cx="17" cy="8" r="2"/><path d="M7 7v10M17 10c0 4-10 3-10 7"/>',
        'cloud'  => '<path d="M7 18a4.5 4.5 0 0 1-.5-9 6 6 0 0 1 11.4 1.6A3.8 3.8 0 0 1 17.5 18z"/>',
        'globe'  => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>',
        'more'   => '<path d="M5 12h.01M12 12h.01M19 12h.01" stroke-width="3"/>',
    ];

    public static function icon(string $name, int $size = 22): string
    {
        return '<svg aria-hidden="true" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . (self::ICONS[$name] ?? '') . '</svg>';
    }
}
