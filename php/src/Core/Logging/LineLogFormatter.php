<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/**
 * Raphp's log line (FRAMEWORK 5.9): `[2026-12-04T10:00:00.123+00:00] channel.LEVEL: message {"context":"as JSON"}`,
 * one line per record (line breaks become spaces), the context left out when empty. An exception in the context is
 * written `[object] (Class(code: N): message at file:line)`, and those it wraps after it. The same lines Monolog
 * wrote with this setting, which Raphp used before P10.8.
 */
final class LineLogFormatter
{
    private const int MAX_DEPTH = 9;

    public function format(LogRecord $record): string
    {
        $line = '[' . $record->datetime->format('Y-m-d\TH:i:s.vP') . '] ' . $record->channel . '.' . $record->level->name() . ': ' . $record->message;
        if ($record->context !== []) {
            $line .= ' ' . $this->json($this->normalize($record->context, 0));
        }
        if ($record->extra !== []) {
            $line .= ' ' . $this->json($this->normalize($record->extra, 0));
        }

        return str_replace(["\r\n", "\r", "\n"], ' ', $line) . "\n";
    }

    private function normalize(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return 'Over ' . self::MAX_DEPTH . ' levels deep, aborting normalization';
        }
        if (is_float($value)) {
            return is_nan($value) ? 'NaN' : (is_infinite($value) ? ($value > 0 ? 'INF' : '-INF') : $value);
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->normalize($item, $depth + 1);
            }

            return $out;
        }
        if ($value instanceof \Throwable) {
            $text = '';
            for ($error = $value; $error !== null; $error = $error->getPrevious()) {
                $text .= ($text === '' ? '' : "\n[previous exception] ") . '[object] (' . $error::class . '(code: ' . $error->getCode() . '): ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine() . ')';
            }

            return $text;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.vP');
        }
        if ($value instanceof \JsonSerializable) {
            return [$value::class => $this->normalize($value->jsonSerialize(), $depth + 1)];
        }
        if ($value instanceof \Stringable) {
            return [$value::class => (string) $value];
        }
        if (is_object($value)) {
            return [$value::class => $this->normalize(get_object_vars($value), $depth + 1)];
        }

        return is_resource($value) ? '[resource(' . get_resource_type($value) . ')]' : '[unknown]';
    }

    private function json(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? '"[unencodable]"' : $json;
    }
}
