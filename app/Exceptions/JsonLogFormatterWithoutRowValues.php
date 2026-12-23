<?php

namespace App\Exceptions;

use Monolog\Formatter\JsonFormatter;
use Throwable;

/**
 * Writes JSON log lines without the row values PostgreSQL puts in its errors.
 *
 * Laravel already logs a failed query with "?" in place of its values, but
 * PostgreSQL's own message can end with a DETAIL section that repeats them:
 * "Failing row contains (...)" or "Key (email)=(...) already exists". The
 * error itself, the constraint's name and the stack trace are kept.
 */
class JsonLogFormatterWithoutRowValues extends JsonFormatter
{
    protected function normalize(mixed $data, int $depth = 0): mixed
    {
        $normalizedData = parent::normalize($data, $depth);

        return is_string($normalizedData) ? $this->removeRowValues($normalizedData) : $normalizedData;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function normalizeException(Throwable $e, int $depth = 0): array
    {
        $normalizedException = parent::normalizeException($e, $depth);

        if (is_string($normalizedException['message'] ?? null)) {
            $normalizedException['message'] = $this->removeRowValues($normalizedException['message']);
        }

        return $normalizedException;
    }

    /**
     * Drops everything from DETAIL on, including the query that Laravel adds after
     * it. Looking for where the values end would let a value imitate that ending.
     */
    private function removeRowValues(string $text): string
    {
        $detailPosition = strpos($text, "\nDETAIL: ");

        return $detailPosition === false ? $text : substr($text, 0, $detailPosition).' [row values removed]';
    }
}
