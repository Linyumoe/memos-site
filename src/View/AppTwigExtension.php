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

    public function getFunctions(): array
    {
        return [
            new TwigFunction('avatar_color', [$this, 'avatarColor']),
            new TwigFunction('initial', [$this, 'initial']),
            new TwigFunction('time_ago', [DateGroup::class, 'relative']),
            new TwigFunction('absolute_time', [DateGroup::class, 'absolute']),
            new TwigFunction('iso_time', [DateGroup::class, 'iso']),
            new TwigFunction('visibility_label', [MemoVisibility::class, 'label']),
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
}
