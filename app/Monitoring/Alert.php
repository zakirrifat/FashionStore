<?php

namespace App\Monitoring;

/**
 * One Telegram message. Field values are plain text: they are HTML-escaped when formatted,
 * so customer input can never inject markup. Never put passwords, tokens, OTPs or session ids in here.
 */
final class Alert
{
    /** @var array<string, string> */
    public array $fields = [];

    public ?string $dedupeKey = null;

    public ?int $dedupeSeconds = null;

    public bool $recovery = false;

    public function __construct(
        public string $type,          // e.g. customer.registered — used to switch alert types off
        public Severity $severity,
        public string $title,
        public string $source = 'web',
    ) {}

    public static function make(string $type, Severity $severity, string $title, string $source = 'web'): self
    {
        return new self($type, $severity, $title, $source);
    }

    public function field(string $label, mixed $value): self
    {
        if ($value !== null && $value !== '') {
            $this->fields[$label] = is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;
        }

        return $this;
    }

    /** Send at most once per $seconds for this key (null = the configured default). */
    public function dedupe(string $key, ?int $seconds = null): self
    {
        $this->dedupeKey = $this->type.'|'.$key;
        $this->dedupeSeconds = $seconds;

        return $this;
    }

    public function asRecovery(): self
    {
        $this->recovery = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type, 'severity' => $this->severity->value, 'title' => $this->title,
            'source' => $this->source, 'fields' => $this->fields, 'recovery' => $this->recovery,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $alert = new self($data['type'], Severity::from($data['severity']), $data['title'], $data['source'] ?? 'web');
        $alert->fields = $data['fields'] ?? [];
        $alert->recovery = (bool) ($data['recovery'] ?? false);

        return $alert;
    }
}
