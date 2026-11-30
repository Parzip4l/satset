<?php

namespace App\Support;

final class ConsumptionType
{
    public const OPTIONS = ['Snack', 'Makan Siang', 'Coffee Break', 'Snack + Makan', 'Lainnya'];

    public const OTHER_RULES = 'exclude_unless:payload.consumption_type,Lainnya|required_if:payload.consumption_type,Lainnya|string|max:500';

    public static function normalize(array $payload): array
    {
        if (($payload['consumption_type'] ?? null) === 'Lainnya') {
            $payload['consumption_other'] = trim((string) ($payload['consumption_other'] ?? ''));
        } else {
            unset($payload['consumption_other']);
        }

        return $payload;
    }

    public static function label(array $payload): string
    {
        $type = $payload['consumption_type'] ?? '-';
        $other = trim((string) ($payload['consumption_other'] ?? ''));

        return $type === 'Lainnya' && $other !== '' ? 'Lainnya: '.$other : $type;
    }
}
