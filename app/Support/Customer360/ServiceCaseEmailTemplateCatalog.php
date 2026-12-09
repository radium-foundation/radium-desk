<?php

namespace App\Support\Customer360;

class ServiceCaseEmailTemplateCatalog
{
    /**
     * @var list<string>
     */
    public const TOKENS = [
        'customer_name',
        'order_id',
        'case_reference',
        'serial',
        'email',
    ];

    /**
     * @return list<array{key: string, label: string, subject: string, body: string}>
     */
    public function definitions(): array
    {
        $rows = config('service_case_email_templates', []);
        if (! is_array($rows)) {
            return [$this->blank()];
        }

        $definitions = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = trim((string) ($row['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $definitions[] = [
                'key' => $key,
                'label' => trim((string) ($row['label'] ?? $key)) ?: $key,
                'subject' => (string) ($row['subject'] ?? ''),
                'body' => (string) ($row['body'] ?? ''),
            ];
        }

        if ($definitions === [] || $definitions[0]['key'] !== 'blank') {
            array_unshift($definitions, $this->blank());
        }

        return $definitions;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{template_key: string, subject: string, body: string}
     */
    public function interpolate(string $templateKey, array $context): array
    {
        $templateKey = trim($templateKey);
        $definition = $this->find($templateKey) ?? $this->blank();

        if ($definition['key'] === 'blank') {
            return [
                'template_key' => 'blank',
                'subject' => '',
                'body' => '',
            ];
        }

        return [
            'template_key' => $definition['key'],
            'subject' => $this->fill($definition['subject'], $context),
            'body' => $this->fill($definition['body'], $context),
        ];
    }

    /**
     * @return array{key: string, label: string, subject: string, body: string}|null
     */
    public function find(string $templateKey): ?array
    {
        foreach ($this->definitions() as $definition) {
            if ($definition['key'] === $templateKey) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function fill(string $template, array $context): string
    {
        $replacements = [];
        foreach (self::TOKENS as $token) {
            $replacements['{'.$token.'}'] = $this->safeValue($context[$token] ?? null);
        }

        return strtr($template, $replacements);
    }

    private function safeValue(mixed $value): string
    {
        $text = trim(strip_tags((string) $value));
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim($text);

        return $text !== '' ? $text : '—';
    }

    /**
     * @return array{key: string, label: string, subject: string, body: string}
     */
    private function blank(): array
    {
        return [
            'key' => 'blank',
            'label' => 'Blank / Custom',
            'subject' => '',
            'body' => '',
        ];
    }
}
