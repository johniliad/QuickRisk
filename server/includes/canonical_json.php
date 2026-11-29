<?php

declare(strict_types=1);

/**
 * QuickRisk — deterministic JSON serialisation.
 *
 * Response identity (the replay digest) must not depend on PHP array insertion order, so object
 * keys are sorted at every depth and lists keep their order. The serialiser is strict: a
 * non-finite number or an unsupported type raises instead of silently becoming `null`, because a
 * digest computed over a coerced value would not identify the response that was actually sent.
 *
 * This is deliberately a project-local contract, not RFC 8785: it sorts keys, preserves list
 * order, escapes slashes and unicode minimally, and makes no claim about number canonicalisation
 * beyond PHP's own float formatting.
 */

/**
 * @param mixed $value
 */
function qk_canonical_json($value): string
{
    return json_encode(
        qk_canonical_value($value),
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
}

/**
 * @param mixed $value
 * @return mixed
 */
function qk_canonical_value($value)
{
    if (is_array($value)) {
        if (array_is_list($value)) {
            $list = [];
            foreach ($value as $entry) {
                $list[] = qk_canonical_value($entry);
            }

            return $list;
        }

        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        $object = new stdClass();
        foreach ($keys as $key) {
            $object->{(string) $key} = qk_canonical_value($value[$key]);
        }

        return $object;
    }

    if (is_object($value)) {
        return qk_canonical_value(get_object_vars($value));
    }

    if (is_float($value) && !is_finite($value)) {
        throw new InvalidArgumentException('Canonical JSON cannot encode a non-finite number.');
    }

    if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
        return $value;
    }

    throw new InvalidArgumentException('Canonical JSON cannot encode a value of type ' . gettype($value) . '.');
}
