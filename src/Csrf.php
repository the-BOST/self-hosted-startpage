<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Protection CSRF sans session : le jeton est un HMAC dérivé d'un secret
 * stocké dans data/secret.php. Il est injecté dans la page et ne peut pas
 * être lu par un site tiers (same-origin policy). La page d'accueil pouvant
 * rester ouverte des jours, un jeton sans expiration évite les erreurs
 * liées à l'expiration d'une session PHP.
 *
 * En complément, l'en-tête Origin (s'il est présent) doit correspondre à l'hôte.
 */
final class Csrf
{
    public static function token(): string
    {
        return hash_hmac('sha256', 'startme-csrf-v1', App::secret());
    }

    public static function check(?string $token): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null && $origin !== 'null') {
            $originHost = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
            if (strcasecmp($originHost, (string) ($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
                throw new ApiException('Origine refusée', 403);
            }
        }
        if (!is_string($token) || !hash_equals(self::token(), $token)) {
            throw new ApiException('Jeton CSRF invalide : rechargez la page', 403);
        }
    }
}
