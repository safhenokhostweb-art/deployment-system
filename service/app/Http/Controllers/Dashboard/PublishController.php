<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Deployment;
use App\Models\LocalProjectMapping;
use App\Models\Project;
use App\Models\PublishJob;
use App\Services\Deployment\DeploymentDispatcher;
use App\Services\Deployment\Artifact\ArtifactService;
use App\Services\Publish\ArtifactCommitSelector;
use App\Services\Publish\AuthoritativeBuildAgentResolver;
use App\Services\Publish\PublishJobService;
use App\Services\Releases\ReleaseReadiness;
use App\Services\Releases\ReleaseRecoveryEligibility;
use App\Services\Releases\ReleaseVerificationStatus;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\GitHubApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Phase 5: One-Click Publish — the dashboard side of the flow described
 * in PublishJobService's docblock. `local_project_mapping_id` identifies
 * which Local Agent to target when a Project has more than one mapping
 * (e.g. two developers' machines); when there is exactly one, the
 * project show view submits it automatically.
 */
class PublishController extends Controller
{
    public function __construct(
        private readonly PublishJobService $publishJobs,
        private readonly ArtifactCommitSelector $artifactCommits,
        private readonly DeploymentDispatcher $deployments,
        private readonly AuthoritativeBuildAgentResolver $buildAgents,
        private readonly ArtifactService $artifacts,
        private readonly GitHubAppClient $github,
        private readonly ReleaseReadiness $releaseReadiness,
        private readonly ReleaseVerificationStatus $releaseVerificationStatus,
        private readonly ReleaseRecoveryEligibility $releaseRecoveryEligibility,
    ) {
    }

    /**
     * Side-effect-free confirmation page for the CURRENT Release (the
     * newest Release row for this project's configured branch — see
     * ReleaseRecoveryEligibility::currentReleaseFor(), the single
     * definition of "current" shared with automatic recovery). Never
     * searches backward to an older ready Release: an existing, non-ready
     * current Release fails closed via readiness below instead.
     */
    public function deployLatestConfirmation(Project $project)
    {
        Gate::authorize('deployments.create');
        Gate::authorize('deploy', $project);
        [$currentCommit, $artifact, $release] = $this->latestRemoteArtifact($project);
        $readiness = $this->releaseReadiness->for($currentCommit, $release, $artifact);
        $verification = $this->releaseVerificationStatus->for($release);

        return view('publish.deploy-latest', compact('project', 'artifact', 'release', 'readiness', 'verification', 'currentCommit'));
    }

    /**
     * Create the exact pending deployment candidate for the CURRENT
     * Release. The Release/Artifact pair is always re-resolved here from
     * the server-side current-Release definition — never taken from the
     * request — so a client cannot influence which Artifact gets used.
     * `reviewed_release_id` carries only what the operator's GET actually
     * displayed, and is used exclusively to detect drift: if a newer
     * Release superseded it between review and confirm, this fails closed
     * rather than silently creating a candidate for a Release the operator
     * never saw (see class docblock invariant: what was reviewed is what
     * gets created).
     */
    public function deployLatest(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('deployments.create');
        Gate::authorize('deploy', $project);

        [$currentCommit, $artifact, $release] = $this->latestRemoteArtifact($project);
        $readiness = $this->releaseReadiness->for($currentCommit, $release, $artifact);
        abort_unless($readiness['deployable'] && $artifact !== null && $release !== null, 409, $readiness['message']);

        $reviewedReleaseId = $request->input('reviewed_release_id');
        abort_unless(
            $reviewedReleaseId !== null && ctype_digit((string) $reviewedReleaseId) && (int) $reviewedReleaseId === $release->id,
            409,
            'The current Release changed since this page was reviewed. Please re-review before creating a deployment candidate.'
        );

        $deployment = $this->deployments->createFromExistingArtifact($project, $artifact, $request->user()->email);

        return redirect()->route('deployments.show', $deployment)
            ->with('status', __('ui.publish.deployment_created_from_artifact', [
                'deployment' => $deployment->id,
                'artifact' => $artifact->id,
                'status' => $deployment->status,
            ]));
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('local_agents.publish');

        $mapping = $project->requires_complete_artifact
            ? $this->buildAgents->resolve($project, $project->branch)
            : $this->resolveMapping($request, $project);

        if ($project->requires_complete_artifact) {
            $validated = $request->validate([
                'commit_hash' => 'nullable|string|regex:/^[0-9a-f]{40}$/',
                'commit_selection_mode' => 'nullable|in:latest,advanced',
                'artifact_action' => 'nullable|in:build,use_existing,rebuild',
            ]);

            $selectionMode = $validated['commit_selection_mode'] ?? ArtifactCommitSelector::MODE_LATEST;
            $remoteHead = $selectionMode === ArtifactCommitSelector::MODE_LATEST ? $this->remoteBranchHead($project, $mapping->effectiveBranch()) : null;
            $commitHash = $this->artifactCommits->resolveCommit($mapping, $selectionMode, $validated['commit_hash'] ?? null, $remoteHead);
            $branch = $mapping->effectiveBranch();
            $existingArtifact = $this->artifactCommits->findAvailableArtifact($project, $commitHash, $branch);
            $artifactAction = $validated['artifact_action'] ?? 'build';

            if ($artifactAction === 'use_existing') {
                abort_unless($existingArtifact !== null, 409, 'No available Artifact exists for the selected project, commit, and branch.');
                abort_unless($selectionMode === ArtifactCommitSelector::MODE_LATEST, 409, 'Advanced commits cannot bypass latest-release review.');

                return redirect()->route('projects.deploy-latest.show', $project)
                    ->with('status', 'Artifact found. Review release readiness and explicitly confirm deployment.');
            }

            if ($existingArtifact !== null && $artifactAction !== 'rebuild' && $selectionMode !== ArtifactCommitSelector::MODE_ADVANCED) {
                return redirect()->route('projects.deploy-latest.show', $project)
                    ->with('status', 'Artifact found. Review release readiness and explicitly confirm deployment.');
            }

            $job = $this->publishJobs->queueArtifactBuild($mapping->localAgent, $project, $commitHash, $branch, $request->user()->email);

            return redirect()->route('projects.publish.show', [$project, $job])
                ->with('status', 'درخواست ساخت Artifact ثبت شد. کارگزار فقط commit مشخص‌شده را می‌خواند، Artifact کامل می‌سازد و چیزی را به GitHub push نمی‌کند.');
        }

        $job = $this->publishJobs->queue($mapping->localAgent, $project, PublishJob::ACTION_STATUS_CHECK, $request->user()->email);

        return redirect()->route('projects.publish.show', [$project, $job])
            ->with('status', 'در حال بررسی تغییرات محلی — کارگزار به‌زودی وضعیت را گزارش می‌کند.');
    }

    public function approve(Request $request, Project $project, PublishJob $publishJob): RedirectResponse
    {
        Gate::authorize('local_agents.publish');

        abort_unless($publishJob->project_id === $project->id, 404);

        $validated = $request->validate([
            'commit_message' => ($publishJob->files_changed_count === 0 ? 'nullable' : 'required') . '|string|max:500',
        ]);

        $this->publishJobs->approve($publishJob, $validated['commit_message'] ?? null, $request->user()->email);

        return redirect()->route('projects.publish.show', [$project, $publishJob])
            ->with('status', 'انتشار تایید شد — کارگزار به‌زودی commit و push را انجام می‌دهد.');
    }

    public function refreshReviewEvidence(Request $request, Project $project, PublishJob $publishJob): RedirectResponse
    {
        Gate::authorize('local_agents.manage');
        abort_unless($publishJob->project_id === $project->id, 404);

        $this->publishJobs->refreshNoSourceChangeReviewEvidence($publishJob, $request->user()->email);

        return redirect()->route('projects.publish.show', [$project, $publishJob])
            ->with('status', 'Review evidence refreshed. Explicit approval is still required.');
    }

    public function rollback(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('local_agents.publish');

        $mapping = $this->resolveMapping($request, $project);

        $job = $this->publishJobs->queue($mapping->localAgent, $project, PublishJob::ACTION_ROLLBACK, $request->user()->email);
        $this->publishJobs->approveRollback($job, $request->user()->email);

        return redirect()->route('projects.publish.show', [$project, $job])
            ->with('status', 'درخواست Rollback ثبت شد — کارگزار به‌زودی آخرین commit را revert می‌کند.');
    }

    public function show(Project $project, PublishJob $publishJob)
    {
        Gate::authorize('local_agents.view');

        abort_unless($publishJob->project_id === $project->id, 404);

        // Phase 5.5: PublishJob and Deployment are deliberately independent
        // (a publish only ever pushes — the GitHub webhook is what actually
        // creates a Deployment for a push, completely unrelated code).
        // Root-cause fix (no-source-change publish gap): a publish that
        // succeeded WITHOUT a push has no webhook, so PublishJobService's
        // bridge created exactly one Deployment and correlated it here
        // (deployment_id). For a no-source-change publish the explicit
        // correlation is the ONLY valid display — falling back to a
        // commit-hash guess would surface an unrelated historical
        // deployment for the same SHA (e.g. the old failed attempt that
        // this publish is re-deploying), which is exactly the misleading
        // association this fix exists to eliminate. Push-based publishes
        // have no correlation and keep the read-only commit-hash lookup so
        // the operator sees the webhook-created deployment.
        $resultingDeployment = null;
        if ($publishJob->status === PublishJob::STATUS_SUCCEEDED && $publishJob->result_commit_hash) {
            $resultingDeployment = $publishJob->no_source_change
                ? $publishJob->deployment
                : ($publishJob->deployment
                    ?? Deployment::where('project_id', $project->id)
                        ->where('commit_hash', $publishJob->result_commit_hash)
                        ->latest()
                        ->first());
        }

        // Live evidence validity for an awaiting_approval review: null for
        // every other state, false when the reviewed evidence no longer
        // matches the current LocalProjectMapping (the view then hides the
        // approval button and points the operator at a new review).
        $reviewEvidenceValid = $publishJob->action === PublishJob::ACTION_STATUS_CHECK && $publishJob->status === PublishJob::STATUS_AWAITING_APPROVAL
            ? $this->publishJobs->reviewEvidenceIsStillValid($publishJob)
            : null;

        return view('publish.show', compact('project', 'publishJob', 'resultingDeployment', 'reviewEvidenceValid'));
    }

    /**
     * Phase 5.5: a failed `publish` can fail at the push step after the
     * commit already succeeded locally (see agent.php's publish branch,
     * fixed this phase to skip re-committing when there's nothing new) —
     * Retry just queues the exact same commit message again via the
     * existing queueApprovedPublish(), identical to what an auto-publish
     * or a change-detection approval already does. No new git logic here.
     */
    public function retry(Request $request, Project $project, PublishJob $publishJob): RedirectResponse
    {
        Gate::authorize('local_agents.publish');

        abort_unless($publishJob->project_id === $project->id, 404);
        abort_unless(
            $publishJob->action === PublishJob::ACTION_PUBLISH && in_array($publishJob->status, [
                PublishJob::STATUS_FAILED,
                PublishJob::STATUS_TIMED_OUT,
                PublishJob::STATUS_ABANDONED,
            ], true),
            409,
            'Only a failed, timed-out, or abandoned publish can be retried.'
        );

        $newJob = $this->publishJobs->queueApprovedPublish(
            $publishJob->localAgent,
            $project,
            (string) $publishJob->commit_message,
            $request->user()->email,
            'retry',
            $publishJob->no_source_change ? [
                'head_sha' => $publishJob->reviewed_head_sha,
                'branch' => $publishJob->reviewed_branch,
                'mapping_id' => $publishJob->reviewed_mapping_id,
            ] : null,
        );

        return redirect()->route('projects.publish.show', [$project, $newJob])
            ->with('status', 'تلاش مجدد ثبت شد — کارگزار به‌زودی دوباره تلاش می‌کند.');
    }

    /**
     * Phase 5.4: a cross-project audit view — everything else already
     * shows PublishJobs scoped to one project (publish.show) or one
     * agent (local-agents.show's "recent publishes" table). Rollback
     * eligibility here mirrors exactly what the project page's own
     * Rollback button already assumes (the project's most recent
     * succeeded publish) — no new rollback logic, just precomputed so
     * the view doesn't run a query per row.
     */
    public function history(Request $request)
    {
        Gate::authorize('local_agents.view');

        $publishJobs = PublishJob::with(['project', 'localAgent'])
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $latestSucceededPublishIds = PublishJob::query()
            ->where('action', PublishJob::ACTION_PUBLISH)
            ->where('status', PublishJob::STATUS_SUCCEEDED)
            ->selectRaw('MAX(id) as id')
            ->groupBy('project_id')
            ->pluck('id')
            ->all();

        return view('publish.history', compact('publishJobs', 'latestSucceededPublishIds'));
    }

    private function resolveMapping(Request $request, Project $project): LocalProjectMapping
    {
        $mappings = LocalProjectMapping::where('project_id', $project->id)
            ->whereHas('localAgent', fn ($query) => $query->where('status', 'approved'))
            ->get();

        abort_if($mappings->isEmpty(), 422, 'This project has no approved Local Agent mapped to it yet.');

        if ($mappings->count() === 1) {
            return $mappings->first();
        }

        $validated = $request->validate([
            'local_project_mapping_id' => 'required|exists:local_project_mappings,id',
        ]);

        $mapping = $mappings->firstWhere('id', (int) $validated['local_project_mapping_id']);
        abort_if($mapping === null, 422, 'The selected local agent is not mapped to this project.');

        return $mapping;
    }

    private function remoteBranchHead(Project $project, string $branch): ?string
    {
        if (! $project->githubAccount?->isConnected() || ! $this->github->isConfigured()) {
            return null;
        }
        $parts = explode('/', trim((string) $project->repository, '/'));
        abort_unless(count($parts) === 2, 422, 'Project repository must be owner/repository for latest release selection.');
        try {
            $token = $this->github->createInstallationToken($project->githubAccount->installation_id)['token'];
            return $this->github->getBranchHead($token, $parts[0], $parts[1], $branch);
        } catch (GitHubApiException $e) {
            abort(502, 'Unable to resolve the configured remote branch HEAD.');
        }
    }

    /**
     * Root-cause fix (deploy-latest stale-commit bug): resolves the
     * CURRENT Release (ReleaseRecoveryEligibility::currentReleaseFor() —
     * the newest Release row for this project's configured branch, the
     * same definition automatic recovery uses) FIRST, then its exact
     * Artifact. Deliberately does not consult GitHub's branch HEAD or a
     * LocalProjectMapping's self-reported remote_tracking_sha as a
     * selector — both are side channels a Local Agent's own heartbeat
     * cadence can leave arbitrarily behind the Hub's own Release table,
     * which is what previously let an old Release/Artifact pair
     * (matching a stale reported commit) shadow a newer ready one. Never
     * searches backward to an older ready Release when the current one
     * isn't ready — callers must fail closed on that via ReleaseReadiness
     * instead.
     *
     * @return array{0: string|null, 1: \App\Models\Artifact|null, 2: \App\Models\Release|null}
     */
    private function latestRemoteArtifact(Project $project): array
    {
        $release = $this->releaseRecoveryEligibility->currentReleaseFor($project);
        $artifact = $release === null
            ? null
            : $this->artifactCommits->findAvailableArtifact($project, $release->commit_hash, $release->branch);

        return [$release?->commit_hash, $artifact, $release];
    }
}
