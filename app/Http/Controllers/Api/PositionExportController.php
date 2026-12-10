<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\ExportPositionsRequest;
use App\Positioning\PositionExport;
use App\Tenancy\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PositionExportController
{
    public function __invoke(ExportPositionsRequest $request, PositionExport $export, OrganizationContext $context): JsonResponse|StreamedResponse
    {
        $organization = $context->organization();
        abort_unless($organization, 403);
        $filters = $request->validated();
        $query = $export->query($organization->id, $filters);
        $headers = ['Cache-Control' => 'private, no-store'];

        if ($filters['format'] === 'csv') {
            return response()->streamDownload(function () use ($query, $export, $context, $organization): void {
                $previous = $context->organization();
                $context->set($organization);
                $output = fopen('php://output', 'wb');
                try {
                    fputcsv($output, PositionExport::COLUMNS, escape: '');
                    foreach ($query->lazyById(500) as $position) {
                        $row = $export->row($position);
                        fputcsv($output, array_map(
                            static fn (string $column): mixed => is_string($row[$column]) && preg_match('/^\s*[=+@-]|^[\t\r\n]/u', $row[$column])
                                ? "'".$row[$column] : $row[$column],
                            PositionExport::COLUMNS,
                        ), escape: '');
                    }
                } finally {
                    fclose($output);
                    $context->set($previous);
                }
            }, 'loratrack-positions.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Accel-Buffering' => 'no']);
        }

        $page = $query->orderBy('id')->simplePaginate((int) ($filters['per_page'] ?? 100));

        return response()->json([
            'data' => $page->getCollection()->map($export->row(...))->values(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ], headers: $headers);
    }
}
