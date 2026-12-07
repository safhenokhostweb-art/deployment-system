<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ops\ServerDiskAgentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServerDiskAgentController extends Controller
{
    public function __construct(
        private readonly ServerDiskAgentService $diskAgent,
    ) {
    }

    public function health(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'service' => 'deployment-system',
            'agent' => 'server-disk-agent',
            'disk' => $this->diskAgent->diskStats(),
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function audit(): JsonResponse
    {
        return response()->json($this->diskAgent->audit());
    }

    public function cleanup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'in:' . implode(',', ServerDiskAgentService::ALLOWED_CATEGORIES)],
            'paths' => ['nullable', 'array'],
            'paths.*' => ['string', 'max:500'],
            'protected_paths' => ['nullable', 'array'],
            'protected_paths.*' => ['string', 'max:500'],
            'actor' => ['nullable', 'string', 'max:120'],
        ]);

        $categories = $data['categories'] ?? [];
        $paths = $data['paths'] ?? [];
        $protectedPaths = $data['protected_paths'] ?? [];

        if ($categories === [] && $paths === []) {
            return response()->json([
                'ok' => false,
                'message' => 'هیچ دسته یا مسیری برای پاک‌سازی ارسال نشده است.',
            ], 422);
        }

        $result = $this->diskAgent->cleanup(
            categories: $categories,
            paths: $paths,
            actor: (string) ($data['actor'] ?? 'system'),
            ipAddress: $request->ip(),
            protectedPaths: $protectedPaths,
        );

        return response()->json($result);
    }

    public function pruneCustomerPackages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'protected_paths' => ['nullable', 'array'],
            'protected_paths.*' => ['string', 'max:500'],
            'actor' => ['nullable', 'string', 'max:120'],
        ]);

        $result = $this->diskAgent->pruneCustomerPackages(
            protectedPaths: $data['protected_paths'] ?? [],
            dryRun: (bool) ($data['dry_run'] ?? false),
            actor: (string) ($data['actor'] ?? 'agent'),
            ipAddress: $request->ip(),
        );

        return response()->json($result);
    }
}
