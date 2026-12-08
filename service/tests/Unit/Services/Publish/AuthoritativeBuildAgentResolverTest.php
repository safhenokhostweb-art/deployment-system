<?php

namespace Tests\Unit\Services\Publish;

use App\Models\LocalAgent;
use App\Models\LocalAgentControlJob;
use App\Models\LocalProjectMapping;
use App\Models\Project;
use App\Services\Publish\AuthoritativeBuildAgentResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuthoritativeBuildAgentResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_agents_always_resolve_to_the_configured_authoritative_agent(): void
    {
        $project = Project::factory()->create(['branch' => 'main']);
        $development = LocalAgent::factory()->approved()->create(['last_seen_at' => now()]);
        $this->mapping($project, $development, '/opt/deployment-agent/workspaces/dev');
        $authoritative = LocalAgent::factory()->productionBuild()->create();
        $expected = $this->mapping($project, $authoritative, '/opt/deployment-agent/workspaces/project');
        $project->update(['authoritative_build_local_agent_id' => $authoritative->id]);

        $resolver = app(AuthoritativeBuildAgentResolver::class);
        $this->assertSame($expected->id, $resolver->resolve($project, 'main')->id);
        $this->assertSame($expected->id, $resolver->resolve($project->fresh(), 'main')->id);
    }

    public function test_offline_authoritative_agent_blocks_without_falling_back_to_online_desktop(): void
    {
        $project = Project::factory()->create(['branch' => 'main']);
        $desktop = LocalAgent::factory()->approved()->create(['last_seen_at' => now()]);
        $this->mapping($project, $desktop, '/opt/deployment-agent/workspaces/desktop');
        $authoritative = LocalAgent::factory()->productionBuild()->create(['last_seen_at' => now()->subHour()]);
        $this->mapping($project, $authoritative, '/opt/deployment-agent/workspaces/project');
        $project->update(['authoritative_build_local_agent_id' => $authoritative->id]);

        $this->assertResolverRejected($project, 'offline');
    }

    public function test_development_agent_cannot_build_even_when_explicitly_selected(): void
    {
        $project = Project::factory()->create(['branch' => 'main']);
        $desktop = LocalAgent::factory()->approved()->create(['last_seen_at' => now()]);
        $this->mapping($project, $desktop, '/opt/deployment-agent/workspaces/desktop');
        $project->update(['authoritative_build_local_agent_id' => $desktop->id]);

        $this->assertResolverRejected($project, 'production_build role');
    }

    public function test_old_agent_version_is_rejected(): void
    {
        [$project, $agent] = $this->authoritativeProject();
        $agent->update(['agent_version' => '1.5.0']);

        $this->assertResolverRejected($project, 'upgrade required');
    }

    public function test_current_version_without_publish_job_binding_capability_is_rejected(): void
    {
        [$project, $agent] = $this->authoritativeProject();
        $agent->update(['capabilities' => ['git' => true, 'laravel_release_manifest' => true]]);

        $this->assertResolverRejected($project, 'assigned_artifact_publish_job_id');
    }

    public function test_current_version_with_publish_job_binding_capability_is_accepted(): void
    {
        [$project, , $mapping] = $this->authoritativeProject();

        $this->assertSame($mapping->id, app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main')->id);
    }

    public function test_stale_report_and_production_like_source_are_rejected(): void
    {
        [$staleProject, , $staleMapping] = $this->authoritativeProject();
        $staleMapping->update([
            'workspace_inventory_received_at' => now()->subHour(),
            'reported_at' => now()->subHour(),
        ]);
        $this->assertResolverRejected($staleProject, 'stale');

        [$unsafeProject, , $unsafeMapping] = $this->authoritativeProject();
        $unsafeMapping->update([
            'local_path' => '/var/www/customer-site',
            'source_workspace_path' => '/var/www/customer-site',
            'production_path' => '/var/www/customer-site',
        ]);
        $this->assertResolverRejected($unsafeProject, 'production-like');
    }

    public function test_fresh_heartbeat_state_allows_build_when_workspace_inventory_is_stale_or_missing(): void
    {
        [$staleInventoryProject, , $staleInventoryMapping] = $this->authoritativeProject();
        $staleInventoryMapping->update([
            'workspace_inventory_received_at' => now()->subHour(),
            'reported_at' => now(),
        ]);
        $this->assertSame(
            $staleInventoryMapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($staleInventoryProject->fresh(), 'main')->id
        );

        [$missingInventoryProject, , $missingInventoryMapping] = $this->authoritativeProject();
        $missingInventoryMapping->update([
            'workspace_inventory_schema_version' => null,
            'workspace_inventory_received_at' => null,
            'workspace_inventory_scanned_at' => null,
            'reported_at' => now(),
        ]);
        $this->assertSame(
            $missingInventoryMapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($missingInventoryProject->fresh(), 'main')->id
        );
    }

    public function test_established_project_with_online_agent_and_valid_head_survives_stale_reports(): void
    {
        [$project, $agent, $mapping] = $this->authoritativeProject();
        \App\Models\Artifact::factory()->physicallyAvailable('ok')->create([
            'project_id' => $project->id,
            'uploaded_by' => $agent->public_id,
        ]);
        $mapping->update([
            'workspace_inventory_received_at' => now()->subHour(),
            'reported_at' => now()->subHour(),
        ]);

        $this->assertSame(
            $mapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main')->id
        );
    }

    public function test_online_agent_with_active_reload_config_and_valid_head_survives_stale_reports(): void
    {
        [$project, $agent, $mapping] = $this->authoritativeProject();
        $mapping->update([
            'workspace_inventory_received_at' => now()->subHour(),
            'reported_at' => now()->subHour(),
        ]);
        LocalAgentControlJob::create([
            'public_id' => 'ctrl-' . str_repeat('a', 12),
            'local_agent_id' => $agent->id,
            'action' => LocalAgentControlJob::ACTION_RELOAD_CONFIG,
            'status' => LocalAgentControlJob::STATUS_QUEUED,
        ]);

        $this->assertSame(
            $mapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main')->id
        );
    }

    public function test_established_project_with_inventory_head_survives_when_heartbeat_head_is_missing(): void
    {
        [$project, $agent, $mapping] = $this->authoritativeProject();
        \App\Models\Artifact::factory()->physicallyAvailable('ok')->create([
            'project_id' => $project->id,
            'uploaded_by' => $agent->public_id,
        ]);
        $mapping->update([
            'local_head_sha' => null,
            'reported_branch' => null,
            'reported_at' => now()->subHour(),
            'workspace_head_sha' => str_repeat('f', 40),
            'workspace_branch' => 'main',
            'workspace_inventory_received_at' => now()->subHour(),
        ]);

        $this->assertSame(
            $mapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main')->id
        );
    }

    public function test_fresh_workspace_inventory_head_satisfies_head_check_when_heartbeat_head_is_missing(): void
    {
        [$project, , $mapping] = $this->authoritativeProject();
        $mapping->update([
            'local_head_sha' => null,
            'reported_branch' => null,
            'reported_at' => null,
            'workspace_head_sha' => str_repeat('e', 40),
            'workspace_branch' => 'main',
            'workspace_inventory_received_at' => now(),
        ]);

        $this->assertSame(
            $mapping->id,
            app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main')->id
        );
    }

    /** @return array{Project, LocalAgent, LocalProjectMapping} */
    private function authoritativeProject(): array
    {
        $project = Project::factory()->create(['branch' => 'main']);
        $agent = LocalAgent::factory()->productionBuild()->create();
        $mapping = $this->mapping($project, $agent, '/opt/deployment-agent/workspaces/project');
        $project->update(['authoritative_build_local_agent_id' => $agent->id]);

        return [$project, $agent, $mapping];
    }

    private function mapping(Project $project, LocalAgent $agent, string $source): LocalProjectMapping
    {
        return LocalProjectMapping::factory()->create([
            'project_id' => $project->id,
            'local_agent_id' => $agent->id,
            'local_path' => $source,
            'source_workspace_path' => $source,
            'production_path' => '/var/www/project',
            'git_branch' => 'main',
            'reported_branch' => 'main',
            'local_head_sha' => str_repeat('a', 40),
            'remote_tracking_sha' => str_repeat('a', 40),
            'working_tree_dirty' => false,
            'reported_at' => now(),
            'workspace_inventory_schema_version' => 1,
            'workspace_inventory_received_at' => now(),
            'workspace_inventory_scanned_at' => now(),
            'workspace_inventory_snapshot_hash' => str_repeat('b', 64),
        ]);
    }

    private function assertResolverRejected(Project $project, string $messageFragment): void
    {
        try {
            app(AuthoritativeBuildAgentResolver::class)->resolve($project->fresh(), 'main');
            $this->fail('Expected authoritative Agent resolution to be blocked.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString($messageFragment, $exception->getMessage());
        }
    }
}
