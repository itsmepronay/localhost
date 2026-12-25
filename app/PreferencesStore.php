<?php
declare(strict_types=1);

namespace Localhost;

/**
 * Persists per-project user preferences (favorites, pins, notes, alias, lifecycle status)
 * separately from automatically discovered project metadata.
 */
final class PreferencesStore
{
    private const ALLOWED_STATUSES = ['active', 'paused', 'archived'];

    private string $filePath;

    public function __construct(private readonly string $storageDir)
    {
        $this->filePath = rtrim($storageDir, '/') . '/preferences.json';
    }

    /**
     * @return array<string, array{
     *   favorite: bool,
     *   pinned: bool,
     *   status: string,
     *   alias: string,
     *   notes: string,
     *   actions: array{open_editor: bool, copy_terminal: bool}
     * }>
     */
    public function all(): array
    {
        if (!is_file($this->filePath) || !is_readable($this->filePath)) {
            return [];
        }
        $raw = @file_get_contents($this->filePath);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['projects']) || !is_array($decoded['projects'])) {
            return [];
        }

        $result = [];
        foreach ($decoded['projects'] as $projectName => $pref) {
            if (!is_string($projectName) || !$this->isValidProjectKey($projectName) || !is_array($pref)) {
                continue;
            }
            $result[$projectName] = $this->normalizePreference($pref);
        }
        return $result;
    }

    /**
     * @return array{
     *   favorite: bool,
     *   pinned: bool,
     *   status: string,
     *   alias: string,
     *   notes: string,
     *   actions: array{open_editor: bool, copy_terminal: bool}
     * }
     */
    public function defaultPreference(): array
    {
        return [
            'favorite' => false,
            'pinned' => false,
            'status' => 'active',
            'alias' => '',
            'notes' => '',
            'actions' => [
                'open_editor' => true,
                'copy_terminal' => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, preference?: array<string, mixed>, persisted?: bool}
     */
    public function updateProject(string $projectName, array $input): array
    {
        if (!$this->isValidProjectKey($projectName)) {
            return ['ok' => false, 'error' => 'Invalid project identifier.'];
        }

        $all = $this->all();
        $existing = $all[$projectName] ?? $this->defaultPreference();
        $merged = array_merge($existing, $input);
        if (isset($input['actions']) && is_array($input['actions'])) {
            $merged['actions'] = array_merge($existing['actions'], $input['actions']);
        }
        $normalized = $this->normalizePreference($merged);
        $all[$projectName] = $normalized;

        $saved = $this->writeAll($all);
        if (!$saved) {
            return [
                'ok' => true,
                'persisted' => false,
                'preference' => $normalized,
                'error' => 'Storage directory is not writable by PHP; preference kept in browser storage.',
            ];
        }

        return [
            'ok' => true,
            'persisted' => true,
            'preference' => $normalized,
        ];
    }

    public function isWritable(): bool
    {
        if (is_file($this->filePath)) {
            return is_writable($this->filePath);
        }
        if (is_dir($this->storageDir)) {
            return is_writable($this->storageDir);
        }
        $parent = dirname($this->storageDir);
        return is_dir($parent) && is_writable($parent);
    }

    private function isValidProjectKey(string $name): bool
    {
        if ($name === '' || strlen($name) > 120) {
            return false;
        }
        if ($name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
            return false;
        }
        return preg_match('/^[A-Za-z0-9._ -]+$/', $name) === 1;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{
     *   favorite: bool,
     *   pinned: bool,
     *   status: string,
     *   alias: string,
     *   notes: string,
     *   actions: array{open_editor: bool, copy_terminal: bool}
     * }
     */
    private function normalizePreference(array $raw): array
    {
        $status = is_string($raw['status'] ?? null) ? strtolower(trim($raw['status'])) : 'active';
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $status = 'active';
        }

        $alias = is_string($raw['alias'] ?? null) ? trim($raw['alias']) : '';
        $alias = (string)(preg_replace('/[\x00-\x1F\x7F]/u', '', $alias) ?? $alias);
        if (mb_strlen($alias) > 80) {
            $alias = mb_substr($alias, 0, 80);
        }

        $notes = is_string($raw['notes'] ?? null) ? trim($raw['notes']) : '';
        $notes = (string)(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $notes) ?? $notes);
        if (mb_strlen($notes) > 1000) {
            $notes = mb_substr($notes, 0, 1000);
        }

        $actions = is_array($raw['actions'] ?? null) ? $raw['actions'] : [];

        return [
            'favorite' => (bool)($raw['favorite'] ?? false),
            'pinned' => (bool)($raw['pinned'] ?? false),
            'status' => $status,
            'alias' => $alias,
            'notes' => $notes,
            'actions' => [
                'open_editor' => (bool)($actions['open_editor'] ?? true),
                'copy_terminal' => (bool)($actions['copy_terminal'] ?? true),
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $projects
     */
    private function writeAll(array $projects): bool
    {
        if (!is_dir($this->storageDir)) {
            if (!@mkdir($this->storageDir, 0775, true) && !is_dir($this->storageDir)) {
                return false;
            }
        }
        if (!is_writable($this->storageDir)) {
            return false;
        }

        $payload = json_encode([
            'version' => 1,
            'updated_at' => time(),
            'projects' => $projects,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($payload)) {
            return false;
        }

        $tmpFile = $this->filePath . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpFile, $payload, LOCK_EX) === false) {
            @unlink($tmpFile);
            return false;
        }

        if (!@rename($tmpFile, $this->filePath)) {
            @unlink($tmpFile);
            return false;
        }

        return true;
    }
}
