<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-01 deployment #457 activated a fresh artifact and lost
 * public/uploads (admin avatars) because the project's preserve list only
 * carried .env, storage and public/storage. Uploads are user data: carry
 * them across every artifact activation for saas-platform.
 *
 * Scoped to saas-platform: customer-site keeps uploads outside the release
 * (artifact_persistent_paths -> /var/www/customer-site-shared/uploads), so
 * copying public/uploads there would replace its symlink with stale bytes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->appendPath('public/uploads');
    }

    public function down(): void
    {
        $this->removePath('public/uploads');
    }

    private function appendPath(string $path): void
    {
        foreach (DB::table('projects')->where('project_key', 'saas-platform')->get() as $project) {
            $paths = json_decode((string) ($project->artifact_preserve_paths ?? '[]'), true);
            $paths = is_array($paths) ? $paths : [];

            if (in_array($path, $paths, true)) {
                continue;
            }

            $paths[] = $path;
            DB::table('projects')->where('id', $project->id)->update([
                'artifact_preserve_paths' => json_encode($paths),
                'updated_at' => now(),
            ]);
        }
    }

    private function removePath(string $path): void
    {
        foreach (DB::table('projects')->where('project_key', 'saas-platform')->get() as $project) {
            $paths = json_decode((string) ($project->artifact_preserve_paths ?? '[]'), true);
            $paths = is_array($paths) ? $paths : [];

            $filtered = array_values(array_filter($paths, static fn ($item): bool => $item !== $path));
            if ($filtered === $paths) {
                continue;
            }

            DB::table('projects')->where('id', $project->id)->update([
                'artifact_preserve_paths' => json_encode($filtered),
                'updated_at' => now(),
            ]);
        }
    }
};
