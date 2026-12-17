<?php

declare(strict_types=1);

namespace App\View;

use App\Domain\MemoVisibility;
use App\Support\DateGroup;
use App\Support\Tags;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class AppTwigExtension extends AbstractExtension
{
    /** @var list<string> */
    private const AVATAR_PALETTE = [
        '#6750A4', '#625B71', '#7D5260', '#006A6A', '#8B5000', '#3F6838',
        '#4A5E9A', '#984061', '#00629E', '#7A5900', '#4A5E2A', '#6B4C3B',
    ];

    /** @var list<string> */
    public const TITLE_COLORS = ['auto', 'primary', 'secondary', 'tertiary', 'rose', 'amber', 'emerald', 'sky', 'violet'];

    /**
     * Local inline SVG icons (no external icon font / CDN request).
     *
     * @var array<string, string>
     */
    private const ICONS = [
        'link' => '<path d="M10 13a5 5 0 0 0 7.07 0l2.12-2.12a5 5 0 0 0-7.07-7.07L10.83 5"/><path d="M14 11a5 5 0 0 0-7.07 0L4.81 13.12a5 5 0 0 0 7.07 7.07L13.17 19"/>',
        'check' => '<path d="M5 12l5 5L20 7"/>',
        'edit' => '<path d="M4 20h4l10.5-10.5a2.83 2.83 0 0 0-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/>',
        'push_pin' => '<path d="M9 4h6l-1 6 3 3v2H7v-2l3-3-1-6z"/><path d="M12 15v6"/>',
        'delete' => '<path d="M4 7h16"/><path d="M10 11v6M14 11v6"/><path d="M6 7l1 13h10l1-13"/><path d="M9 7V4h6v3"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
        'close' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'theme' => '<circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 0 0 18z" fill="currentColor" stroke="none"/>',
        'arrow_drop_down' => '<path d="M7 10l5 5 5-5z" fill="currentColor" stroke="none"/>',
        'more_horiz' => '<circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
        'public' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
        'group' => '<circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0 1 12 0"/><path d="M16 5.5a3 3 0 0 1 0 5.5M17 14a6 6 0 0 1 4 6"/>',
        'lock' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'bold' => '<path d="M7 5h6a3.5 3.5 0 0 1 0 7H7z"/><path d="M7 12h7a3.5 3.5 0 0 1 0 7H7z"/>',
        'italic' => '<path d="M10 5h8M6 19h8M14 5l-4 14"/>',
        'strike' => '<path d="M4 12h16"/><path d="M8 8a3 3 0 0 1 3-3h3a3 3 0 0 1 3 3M7 16a3 3 0 0 0 3 3h4a3 3 0 0 0 3-3"/>',
        'heading' => '<path d="M6 4v16M18 4v16M6 12h12"/>',
        'sup' => '<path d="M4 19l7-12M11 19L4 7"/><path d="M17 8V4h4M17 4l4 4"/>',
        'sub' => '<path d="M4 17l7-12M11 17L4 5"/><path d="M17 16h4v4M21 20l-4-4"/>',
        'quote' => '<path d="M6 8h5v5H6c0 3-1 4-3 5M15 8h5v5h-5c0 3-1 4-3 5"/>',
        'code' => '<path d="M8 8l-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14"/>',
        'ul' => '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r="1.2" fill="currentColor" stroke="none"/><circle cx="4.5" cy="12" r="1.2" fill="currentColor" stroke="none"/><circle cx="4.5" cy="18" r="1.2" fill="currentColor" stroke="none"/>',
        'ol' => '<path d="M10 6h10M10 12h10M10 18h10"/><path d="M4 5h1v4M4 12h2l-2 3h2M4 18h2v3H4"/>',
        'task' => '<path d="M4 6l2 2 3-3M4 13l2 2 3-3M13 7h7M13 14h7"/>',
        'hr' => '<path d="M4 12h16"/>',
        'table' => '<rect x="4" y="5" width="16" height="14" rx="2"/><path d="M4 10h16M4 15h16M10 5v14M15 5v14"/>',
        'arrow_upward' => '<path d="M12 20V5M6 11l6-6 6 6"/>',
        'logout' => '<path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 3v2M12 19v2M4.2 7.5l1.7 1M18.1 15.5l1.7 1M4.2 16.5l1.7-1M18.1 8.5l1.7-1"/>',
        'dashboard' => '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>',
        'expand_more' => '<path d="M6 9l6 6 6-6"/>',
    ];

    public function getFunctions(): array
    {
        return [
            new TwigFunction('avatar_color', [$this, 'avatarColor']),
            new TwigFunction('initial', [$this, 'initial']),
            new TwigFunction('time_ago', [DateGroup::class, 'relative']),
            new TwigFunction('absolute_time', [DateGroup::class, 'absolute']),
            new TwigFunction('iso_time', [DateGroup::class, 'iso']),
            new TwigFunction('visibility_label', [MemoVisibility::class, 'label']),
            new TwigFunction('title_color_class', [$this, 'titleColorClass']),
            new TwigFunction('icon', [$this, 'icon'], ['is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('content', [$this, 'content'], ['is_safe' => ['html']]),
        ];
    }

    public function avatarColor(int|string $seed): string
    {
        $index = crc32((string) $seed) % count(self::AVATAR_PALETTE);
        return self::AVATAR_PALETTE[$index];
    }

    public function initial(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '?';
        }
        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    }

    public function content(string $content): string
    {
        return Tags::renderPlain($content);
    }

    public function titleColorClass(?string $color): string
    {
        $color = strtolower(trim((string) $color));
        return in_array($color, self::TITLE_COLORS, true) ? $color : 'auto';
    }

    public function icon(string $name): string
    {
        $inner = self::ICONS[$name] ?? '';
        if ($inner === '') {
            return '';
        }
        return '<svg class="icon-svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
            . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . $inner . '</svg>';
    }
}
