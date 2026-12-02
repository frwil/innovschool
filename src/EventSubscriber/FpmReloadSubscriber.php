<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Rechargement différé de PHP-FPM.
 *
 * Demandé pendant une requête (ex. changement du mot de passe MySQL dans le
 * wizard d'installation), exécuté APRÈS l'envoi de la réponse
 * (kernel.terminate). Un SIGUSR2 immédiat tuait le worker en train de
 * répondre → 502 Bad Gateway côté nginx.
 */
class FpmReloadSubscriber implements EventSubscriberInterface
{
    private bool $reloadPending = false;

    public function requestReload(): void
    {
        $this->reloadPending = true;
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        if (!$this->reloadPending) {
            return;
        }
        $this->reloadPending = false;
        if (function_exists('posix_kill')) {
            @posix_kill(1, SIGUSR2);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => ['onKernelTerminate', -1000]];
    }
}
