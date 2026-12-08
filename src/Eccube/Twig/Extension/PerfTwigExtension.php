<?php

/*
 * 計測用 (本ブランチ限定、 merge 対象外)。
 *
 * Twig 内で `{% set _t = perf_now() %}` ... `{{ perf_log_since('label', _t) }}`
 * の形でセクション時間を測る。
 */

namespace Eccube\Twig\Extension;

use Eccube\EventListener\PerfMeasureListener;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class PerfTwigExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('perf_now', [$this, 'perfNow']),
            new TwigFunction('perf_log_since', [$this, 'perfLogSince']),
            new TwigFunction('perf_mark', [$this, 'perfMark']),
        ];
    }

    public function perfNow(): float
    {
        return hrtime(true);
    }

    public function perfLogSince(string $label, float $startNs): string
    {
        PerfMeasureListener::devLog('TWIG '.$label, $startNs);

        return '';
    }

    public function perfMark(string $label): string
    {
        PerfMeasureListener::devLogMs('TWIG mark: '.$label, 0);

        return '';
    }
}
