<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Stockage dans un fichier JSON, sans aucune extension PHP requise.
 *
 * - Le fichier porte l'extension .php et commence par « <?php exit; ?> » : même si
 *   le serveur ignore les .htaccess, une requête HTTP directe n'affiche rien.
 * - Écritures sous verrou exclusif (flock), puis remplacement atomique (rename) :
 *   les lectures ne voient jamais un fichier à moitié écrit.
 * - write() est ré-entrant : un appel imbriqué travaille sur les mêmes données
 *   (équivalent d'une transaction ; rien n'est écrit si une exception survient).
 */
final class Store
{
    private const HEADER = "<?php exit; ?>\n";

    private ?array $tx = null;     // données en cours de modification
    private ?array $cache = null;  // dernière version lue/écrite

    public function __construct(private string $file, private array $default = [])
    {
    }

    public function exists(): bool
    {
        return is_file($this->file);
    }

    public function read(): array
    {
        if ($this->tx !== null) {
            return $this->tx;
        }
        return $this->cache ??= $this->load();
    }

    /** Exécute $fn(array &$data) sous verrou puis enregistre. Retourne le résultat de $fn. */
    public function write(callable $fn): mixed
    {
        if ($this->tx !== null) {
            return $fn($this->tx);
        }
        $lock = fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Impossible de verrouiller ' . basename($this->file) . ' (permissions du dossier data/ ?)');
        }
        flock($lock, LOCK_EX);
        try {
            $this->tx = $this->load();
            $result = $fn($this->tx);
            $this->save($this->tx);
            $this->cache = $this->tx;
            return $result;
        } finally {
            $this->tx = null;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function delete(): void
    {
        @unlink($this->file);
        @unlink($this->file . '.lock');
        $this->cache = null;
    }

    private function load(): array
    {
        if (!is_file($this->file)) {
            return $this->default;
        }
        $raw = (string) @file_get_contents($this->file);
        if (str_starts_with($raw, self::HEADER)) {
            $raw = substr($raw, strlen(self::HEADER));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Fichier de données illisible : ' . basename($this->file));
        }
        return $data + $this->default;
    }

    private function save(array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, self::HEADER . $json) === false) {
            throw new \RuntimeException('Écriture impossible dans le dossier data/ (permissions ?)');
        }
        @chmod($tmp, 0664);
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException('Écriture impossible de ' . basename($this->file));
        }
    }
}
