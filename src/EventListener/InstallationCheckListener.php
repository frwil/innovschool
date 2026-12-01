<?php

namespace App\EventListener;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Marquage d'installation : fichier `installed.lock` à la racine du projet
 * (visible aussi côté hôte, ce qui permet au script de setup de détecter la
 * fin du wizard).
 *
 *  - Fichier absent  → toute l'application redirige vers /install (le wizard),
 *    sauf le wizard lui-même et les routes internes Symfony.
 *  - Fichier présent → /install est inaccessible (l'app est installée).
 *
 * Supprimer le fichier relance le processus d'installation : le wizard détecte
 * la base existante et propose la réinitialisation (tout est supprimé SAUF le
 * compte superadmin, après confirmation par son mot de passe).
 *
 * NB : test sur le CHEMIN (pas sur _route, indisponible à ce stade) pour
 * éviter toute boucle de redirection.
 */
class InstallationCheckListener
{
    public function __construct(
        private string $projectDir,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path    = rtrim($request->getPathInfo(), '/');

        // Routes internes Symfony (_wdt, _profiler, _error…) : ne jamais rediriger.
        if (str_starts_with($request->getPathInfo(), '/_')) {
            return;
        }

        $installed = is_file($this->projectDir . '/installed.lock');

        if (!$installed && $path !== '/install') {
            $event->setResponse(new RedirectResponse('/install'));
            return;
        }

        if ($installed && $path === '/install') {
            $event->setResponse(new RedirectResponse('/'));
        }
    }
}
