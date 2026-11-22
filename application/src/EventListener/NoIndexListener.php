<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Das CRM ist privat: keine Seite und keine Datei soll in Suchmaschinen landen.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final class NoIndexListener
{
    public function __invoke(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set('X-Robots-Tag', 'noindex, nofollow');
    }
}
