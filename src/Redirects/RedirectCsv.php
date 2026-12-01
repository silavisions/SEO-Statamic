<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Redirects;

/**
 * Pure CSV codec for redirect rules (`from,to,status[,match,enabled]`). Framework-agnostic and
 * unit-testable: import is tolerant (skips the header and malformed rows, fills
 * a default status) so a hand-edited file never throws.
 */
final class RedirectCsv
{
    private const ALLOWED_STATUSES = [301, 302, 307, 308, 410];

    private const HEADER = ['from', 'to', 'status', 'match', 'enabled'];

    /**
     * @param list<array<string,mixed>> $rows
     */
    public function export(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::HEADER, escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, [
                (string) ($row['from'] ?? ''),
                (string) ($row['to'] ?? ''),
                (string) ($row['status'] ?? 301),
                ($row['match'] ?? 'exact') === 'prefix' ? 'prefix' : 'exact',
                array_key_exists('enabled', $row) && ! $row['enabled'] ? '0' : '1',
            ], escape: '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return list<array{from: string, to: string, status: int, match?: string, enabled?: bool}>
     */
    public function import(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $rows = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = str_getcsv($line, escape: '');
            $from = trim((string) ($cells[0] ?? ''));
            $to = trim((string) ($cells[1] ?? ''));

            if ($from === '' || $this->isHeader($from)) {
                continue;
            }

            $status = (int) ($cells[2] ?? 301);

            if (! in_array($status, self::ALLOWED_STATUSES, true)) {
                $status = 301;
            }

            if ($to === '' && $status !== 410) {
                continue;
            }

            $row = ['from' => $from, 'to' => $to, 'status' => $status];

            // Optional columns; absent or default values add nothing to the rule.
            if (strtolower(trim((string) ($cells[3] ?? ''))) === 'prefix') {
                $row['match'] = 'prefix';
            }

            if (in_array(strtolower(trim((string) ($cells[4] ?? ''))), ['0', 'false', 'no', 'off'], true)) {
                $row['enabled'] = false;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function isHeader(string $from): bool
    {
        return strtolower($from) === 'from';
    }
}