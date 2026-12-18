<?php

namespace App\Support;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPage
{
    public static function render(string $component, array $props = []): View
    {
        $admin = Auth::guard('admin')->user();

        return view('app', [
            'page' => array_merge([
                'component' => $component,
                'account' => $admin ? [
                    'id' => $admin->id,
                    'name' => $admin->admin_name,
                    'roleLabel' => $admin->roleLabel(),
                    'permissions' => $admin->allowed(),
                ] : null,
            ], $props),
        ]);
    }

    /** 목록 화면 한 페이지에 보여 줄 줄 수 */
    public const PER_PAGE = 20;

    public static function page(): int
    {
        return max(1, (int) request()->query('page', 1));
    }

    public static function money(?float $value): float
    {
        return (float) ($value ?? 0);
    }

    public static function badge(string $text, string $tone = 'info'): array
    {
        return ['text' => $text, 'tone' => $tone];
    }

    public static function date(mixed $value, string $format = 'Y-m-d H:i'): ?string
    {
        return $value ? Carbon::parse($value)->format($format) : null;
    }

    /** select 옵션 목록 (맨 앞에 '전체') */
    public static function options(array $map, bool $all = true): array
    {
        $out = $all ? [['value' => '', 'label' => '전체']] : [];
        foreach ($map as $value => $label) {
            $out[] = ['value' => (string) $value, 'label' => $label];
        }

        return $out;
    }

    /** 결과 쿼리를 페이지로 잘라 rows 만 만들어 돌려준다. [rows, total, page, lastPage] */
    public static function paginate($query, callable $mapper): array
    {
        $total = (clone $query)->count();
        $page = min(self::page(), max(1, (int) ceil($total / self::PER_PAGE)));
        $items = $query->forPage($page, self::PER_PAGE)->get();

        return [
            'rows' => $items->map($mapper)->values()->all(),
            'total' => $total,
            'page' => $page,
            'lastPage' => max(1, (int) ceil($total / self::PER_PAGE)),
        ];
    }

    /** 엑셀에서 한글이 깨지지 않게 BOM 을 붙인 CSV 로 내려받게 한다. */
    public static function csv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($cell) => is_array($cell) ? ($cell['text'] ?? '') : $cell, $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** 날짜 범위 필터(from/to)를 쿼리에 적용한다. */
    public static function dateRange($query, string $column, ?string $from, ?string $to): void
    {
        if ($from) {
            $query->where($column, '>=', $from.' 00:00:00');
        }
        if ($to) {
            $query->where($column, '<=', $to.' 23:59:59');
        }
    }

    public static function claimType(?string $type): string
    {
        return ['CANCEL' => '취소', 'RETURN' => '반품·환불', 'EXCHANGE' => '교환'][$type] ?? (string) $type;
    }
}
