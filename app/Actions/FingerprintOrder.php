<?php

namespace App\Actions;

/**
 * sha1 of a canonical JSON of the order's watched fields.
 *
 * Object keys are sorted recursively so the same data always gives the same
 * hash; list order is kept because it is meaningful (e.g. status_history).
 */
class FingerprintOrder
{
    /**
     * @param  array<array-key, mixed>  $order
     */
    public function handle(array $order): string
    {
        $watched = [];

        foreach (config()->array('watcher.fingerprint_fields') as $path) {
            if (is_string($path)) {
                $watched[$path] = data_get($order, $path);
            }
        }

        return sha1(json_encode(
            $this->canonicalize($watched),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        ));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
}
