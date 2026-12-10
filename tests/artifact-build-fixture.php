<?php
function canonical(mixed $value): string
{
    if ($value === null) return 'null';
    if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) throw new RuntimeException('encode failed');
        return $encoded;
    }
    if (!is_array($value)) throw new RuntimeException('unsupported canonical value');
    if (array_is_list($value)) {
        return '[' . implode(',', array_map('canonical', $value)) . ']';
    }
    ksort($value, SORT_STRING);
    $parts = [];
    foreach ($value as $key => $item) {
        $parts[] = json_encode((string)$key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ':' . canonical($item);
    }
    return '{' . implode(',', $parts) . '}';
}

function buildManifest(
    string $format,
    string $mediaType,
    string $fileName,
    string $bytes,
    string $manuscriptId = 'manuscript-1'
): array {
    $output = [
        'format' => $format,
        'mediaType' => $mediaType,
        'fileName' => $fileName,
        'byteLength' => strlen($bytes),
        'digest' => ['algorithm' => 'sha256', 'value' => hash('sha256', $bytes)],
    ];
    $manifest = [
        'model' => 'omi-publication-build',
        'version' => '0.1.0',
        'manuscript' => [
            'id' => $manuscriptId,
            'revisionId' => 'revision-1',
            'stateDigest' => [
                'algorithm' => 'sha256',
                'value' => str_repeat('1', 64),
                'canonicalization' => 'omi-manuscript-state-json-v1',
            ],
        ],
        'profile' => [
            'id' => 'default',
            'version' => '1.0.0',
            'digest' => [
                'algorithm' => 'sha256',
                'value' => str_repeat('2', 64),
                'canonicalization' => 'omi-publication-profile-json-v1',
            ],
        ],
        'output' => $output,
        ...(($format === 'pdf-print' || $format === 'pdf-interactive') ? [
            'rendererInput' => [
                'mediaType' => 'text/html;charset=utf-8',
                'byteLength' => 31,
                'digest' => [
                    'algorithm' => 'sha256',
                    'value' => hash('sha256', '<html><body>PDF</body></html>'),
                ],
            ],
        ] : []),
        'generator' => [
            'application' => 'open-manuscript-studio',
            'applicationVersion' => '0.2.0-beta.1',
            'applicationBuild' => '1030',
            'applicationCommit' => str_repeat('a', 40),
            'renderer' => $format === 'pdf-print' || $format === 'pdf-interactive'
                ? 'vivliostyle-cli'
                : 'open-manuscript-studio',
            'rendererVersion' => $format === 'pdf-print' || $format === 'pdf-interactive'
                ? '11.0.4'
                : '0.2.0-beta.1',
        ],
    ];
    $identity = $manifest;
    $manifest['id'] = 'urn:omi:publication-build:sha256:' . hash('sha256', canonical($identity));
    $manifest['createdAt'] = '2026-09-18T11:30:00.000Z';

    // Match Studio field order only for readability; canonical verification is order-independent.
    return [
        'model' => $manifest['model'],
        'version' => $manifest['version'],
        'id' => $manifest['id'],
        'createdAt' => $manifest['createdAt'],
        'manuscript' => $manifest['manuscript'],
        'profile' => $manifest['profile'],
        'output' => $manifest['output'],
        ...(isset($manifest['rendererInput']) ? ['rendererInput' => $manifest['rendererInput']] : []),
        'generator' => $manifest['generator'],
    ];
}
