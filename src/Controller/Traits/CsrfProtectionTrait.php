<?php

namespace App\Controller\Traits;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validation du jeton CSRF pour les routes POST construites à la main
 * (hors composant Form, dont la protection est automatique).
 *
 * Convention « api » : le jeton est exposé par
 * <meta name="_csrf_token" content="{{ csrf_token('api') }}"> dans
 * base.html.twig, envoyé automatiquement par le prefilter jQuery global
 * (POST AJAX) ou via un champ caché _csrf_token dans les formulaires HTML.
 */
trait CsrfProtectionTrait
{
    /** Vrai si le jeton CSRF transmis est valide pour l'intention donnée. */
    protected function csrfValid(Request $request, string $intention = 'api'): bool
    {
        // Le jeton arrive dans le corps (POST/PUT/PATCH) ou en query string (DELETE).
        $token = $request->request->get('_csrf_token') ?: $request->query->get('_csrf_token');

        return $this->isCsrfTokenValid($intention, $token);
    }

    /** Réponse JSON d'échec CSRF (même style que les erreurs AJAX de l'app). */
    protected function csrfFailureJson(): JsonResponse
    {
        return $this->json(
            ['status' => 'error', 'message' => 'Jeton CSRF invalide. Rechargez la page puis réessayez.'],
            Response::HTTP_BAD_REQUEST
        );
    }
}
