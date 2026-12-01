<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Images de fond : upload ou téléchargement depuis une URL, stockées dans data/backgrounds.
 */
final class Backgrounds
{
    private const ALLOWED = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',   // GIF animés acceptés (fonds start.me)
    ];

    /** Traite un fichier envoyé via $_FILES. Retourne le nom du fichier stocké. */
    public static function fromUpload(array $file): string
    {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            throw new ApiException(match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux (10 Mo maximum)',
                UPLOAD_ERR_NO_FILE => 'Aucun fichier reçu',
                default => 'Échec de l\'envoi du fichier (code ' . $err . ')',
            });
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new ApiException('Fichier invalide');
        }
        if (filesize($file['tmp_name']) > (int) App::config('bg_max_bytes')) {
            throw new ApiException('Fichier trop volumineux (10 Mo maximum)');
        }
        return self::store((string) file_get_contents($file['tmp_name']));
    }

    /** Télécharge une image distante (protection SSRF via Http) et la stocke localement. */
    public static function fromUrl(string $url): string
    {
        $url = Util::normalizeUrl($url) ?? throw new ApiException('URL invalide (http ou https uniquement)');
        try {
            $res = Http::get($url, (int) App::config('bg_max_bytes'), 'image/webp,image/png,image/jpeg,image/gif;q=0.9,image/*;q=0.8');
        } catch (FetchException $e) {
            throw new ApiException('Téléchargement impossible : ' . $e->getMessage());
        }
        return self::store($res['body']);
    }

    /** Valide le contenu réel de l'image puis l'écrit sous un nom aléatoire. */
    public static function store(string $data): string
    {
        if (strlen($data) > (int) App::config('bg_max_bytes')) {
            throw new ApiException('Image trop volumineuse (10 Mo maximum)');
        }
        $mime = Util::sniffImage($data) ?? '';
        $ext = self::ALLOWED[$mime] ?? null;
        if ($ext === null) {
            throw new ApiException('Format non accepté : JPG, PNG, WebP ou GIF uniquement');
        }
        $info = @getimagesizefromstring($data);
        if ($info === false || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1) {
            throw new ApiException('Image corrompue ou invalide');
        }
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        $path = App::path('backgrounds/' . $name);
        if (file_put_contents($path, $data, LOCK_EX) === false) {
            throw new ApiException('Écriture impossible dans data/backgrounds (permissions ?)', 500);
        }
        @chmod($path, 0664);
        return $name;
    }

    /** Nom de fichier sûr (aucun chemin) ou null. */
    public static function safeName(string $name): ?string
    {
        return preg_match('/^[a-f0-9]{24}\.(jpg|png|webp|gif)$/', $name) ? $name : null;
    }

    /** Supprime un fond qui n'est plus utilisé par aucune page. */
    public static function deleteIfUnused(string $name): void
    {
        $name = self::safeName($name);
        if ($name !== null && !(new Repository(App::store()))->backgroundUsed($name)) {
            @unlink(App::path('backgrounds/' . $name));
        }
    }
}
