<?php

/*
 * このファイルは計測用 (本ブランチ限定)。 本体 merge 対象外。
 */

namespace Eccube\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class PerfMeasureListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            // 早い順序で実行したいので priority 高め (request) / 低め (response/terminate)
            KernelEvents::REQUEST => ['onRequest', 9999],
            KernelEvents::CONTROLLER => ['onController', 9999],
            KernelEvents::RESPONSE => ['onResponse', -9999],
            KernelEvents::TERMINATE => ['onTerminate', -9999],
        ];
    }

    private static int $subRequestCount = 0;
    private static string $currentControllerTag = 'boot';
    private static array $controllerStack = [];

    public static function currentControllerTag(): string
    {
        return self::$currentControllerTag;
    }

    public function onRequest(RequestEvent $event): void
    {
        $event->getRequest()->attributes->set('_perf_request_start', hrtime(true));
        if (!$event->isMainRequest()) {
            ++self::$subRequestCount;
        }
    }

    public function onController(ControllerEvent $event): void
    {
        $req = $event->getRequest();
        $tag = $event->isMainRequest() ? 'main' : 'sub';
        $start = $req->attributes->get('_perf_request_start');
        if ($start !== null) {
            self::perfLog("Listener[$tag]::request->controller", $start);
        }
        $req->attributes->set('_perf_controller_start', hrtime(true));

        $controller = $event->getController();
        if (is_array($controller)) {
            $name = (is_object($controller[0]) ? $controller[0]::class : $controller[0]).'::'.$controller[1];
        } elseif (is_string($controller)) {
            $name = $controller;
        } elseif (is_object($controller)) {
            $name = $controller::class.'::__invoke';
        } else {
            $name = '(unknown)';
        }
        $req->attributes->set('_perf_controller_name', $name);

        // 短縮タグ (SQL ログ用)
        $shortName = preg_replace('/.*\\\\/', '', $name);
        self::$controllerStack[] = self::$currentControllerTag;
        self::$currentControllerTag = $shortName;
    }

    public function onResponse(ResponseEvent $event): void
    {
        $req = $event->getRequest();
        $tag = $event->isMainRequest() ? 'main' : 'sub';
        $start = $req->attributes->get('_perf_controller_start');
        $name = $req->attributes->get('_perf_controller_name', '(unknown)');
        if ($start !== null) {
            self::perfLog("Listener[$tag]::controller->response :: $name", $start);
        }
        $req->attributes->set('_perf_response_start', hrtime(true));

        // controller タグを pop
        self::$currentControllerTag = array_pop(self::$controllerStack) ?? 'boot';
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $req = $event->getRequest();
        $resStart = $req->attributes->get('_perf_response_start');
        if ($resStart !== null) {
            self::perfLog('Listener[main]::response->terminate', $resStart);
        }
        $totalStart = $req->attributes->get('_perf_request_start');
        if ($totalStart !== null) {
            self::perfLog('Listener[main]::request->terminate (TOTAL)', $totalStart);
        }
        self::perfLog('Listener::sub-request count = '.self::$subRequestCount, hrtime(true));
        self::$subRequestCount = 0;
        self::perfLog('---', hrtime(true));
    }

    public static function devLog(string $label, float $startNs): void
    {
        self::perfLog($label, $startNs);
    }

    public static function devLogMs(string $label, float $ms): void
    {
        $logDir = __DIR__.'/../../../var/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        @file_put_contents(
            $logDir.'/perf.log',
            sprintf("[%s] %s: %.3f ms\n", date('H:i:s.v'), $label, $ms),
            FILE_APPEND
        );
    }

    private static function perfLog(string $label, float $startNs): void
    {
        $ms = (hrtime(true) - $startNs) / 1_000_000;
        $logDir = __DIR__.'/../../../var/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        @file_put_contents(
            $logDir.'/perf.log',
            sprintf("[%s] %s: %.3f ms\n", date('H:i:s.v'), $label, $ms),
            FILE_APPEND
        );
    }
}
