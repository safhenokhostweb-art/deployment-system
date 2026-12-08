<?php

declare(strict_types=1);

namespace LocalAgent;

/**
 * Root-cause fix (production has no access to repo.packagist.org,
 * api.github.com, or the npm registry): the full local pipeline a
 * publish now runs — composer/npm build (LocalBuildRunner), archive +
 * vendor/public-build assembly (ArtifactBuilder), then the two-phase
 * upload — with a typed failure_code identifying exactly which stage
 * failed. Unlike the previous "best-effort, never blocks the publish"
 * design, a publish is now only ever reported `succeeded` once ALL of
 * build, archive, and upload have succeeded — see agent.php's publish
 * handling. A project with neither composer.json nor package.json
 * never reaches the composer/npm stages at all (LocalBuildRunner skips
 * them silently), so this adds no new failure surface for a project
 * that doesn't need either.
 *
 * Root-cause fix (v1.4.2): composer/npm now run inside an isolated
 * BuildWorkspace, never the developer's real working tree — see
 * BuildWorkspace's own docblock for the real `npm ci` EPERM bug this
 * fixes. This class owns the workspace's whole lifecycle: prune stale
 * leftovers, create, populate (WorkspaceSourcePreparer), build, and —
 * in a `finally` block, so it runs on every exit path including every
 * failure branch below — clean up. A cleanup failure is only ever
 * logged (BuildWorkspace::cleanup() never throws); it can never turn an
 * otherwise-successful publish into a failed one, or vice versa.
 */
final class ArtifactUploader
{
    private const CHUNK_SIZE_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly LocalBuildRunner $buildRunner,
        private readonly WorkspaceSourcePreparer $sourcePreparer,
        private readonly ArtifactBuilder $builder,
        private readonly Client $client,
        private readonly Logger $logger,
        private readonly string $workspaceBaseDir,
        private readonly int $workspaceTtlSeconds = 86400,
        /** @var array<string, array{application_root?: string}> */
        private readonly array $buildProfiles = [],
        private readonly ?RetryPolicy $retryPolicy = null,
        /** Agent build that produced the artifact — written into the artifact's release manifest. */
        private readonly ?string $agentVersion = null,
        private readonly ?string $agentId = null,
    ) {
    }

    /**
     * @return array{succeeded: bool, message: string, failureCode: ?string}
     */
    public function buildAndUpload(string $projectKey, string $repositoryPath, string $commitHash, string $branch, string $jobId, ?callable $onTick = null, string $applicationRoot = '.'): array
    {
        return $this->buildAndUploadFromPreparedSource(
            $projectKey,
            $repositoryPath,
            $commitHash,
            $branch,
            $jobId,
            fn (BuildWorkspace $workspace) => $this->sourcePreparer->prepare($workspace, $repositoryPath, $commitHash, $onTick, $this->buildProfiles[$projectKey]['application_root'] ?? $applicationRoot),
            $onTick,
            $applicationRoot,
        );
    }

    /**
     * @return array{succeeded: bool, message: string, failureCode: ?string}
     */
    public function buildAndUploadRemoteCommit(string $projectKey, string $repositoryPath, string $repositoryUrl, string $remoteName, string $commitHash, string $branch, string $jobId, ?callable $onTick = null, string $applicationRoot = '.', array $dependencyContract = [], array $dependencyAllowlist = [], array $repositoryMappings = [], array $evidenceContract = []): array
    {
        return $this->buildAndUploadFromPreparedSource(
            $projectKey,
            $repositoryPath,
            $commitHash,
            $branch,
            $jobId,
            fn (BuildWorkspace $workspace) => $this->sourcePreparer->prepareRemoteCommit($workspace, $repositoryPath, $repositoryUrl, $remoteName, $branch, $commitHash, $onTick, $dependencyContract, $dependencyAllowlist, $repositoryMappings, $projectKey, $this->buildProfiles[$projectKey]['application_root'] ?? $applicationRoot),
            $onTick,
            $applicationRoot,
            $evidenceContract,
        );
    }

    /**
     * @param callable(BuildWorkspace): array{commitTimestamp: int, sourcePaths?: array<int, string>} $prepareSource
     * @return array{succeeded: bool, message: string, failureCode: ?string}
     */
    private function buildAndUploadFromPreparedSource(string $projectKey, string $repositoryPath, string $commitHash, string $branch, string $jobId, callable $prepareSource, ?callable $onTick = null, string $applicationRoot = '.', array $evidenceContract = []): array
    {
        BuildWorkspace::pruneStale($this->workspaceBaseDir, $this->workspaceTtlSeconds, $this->logger);

        $workspace = null;
        $archivePath = null;

        try {
            $this->logger->info("Artifact {$jobId}: workspace preparation started for {$commitHash}.");
            $workspace = BuildWorkspace::create($this->workspaceBaseDir, $projectKey, $jobId);
            $prepared = $prepareSource($workspace);
            $this->logger->info("Artifact {$jobId}: workspace preparation completed.");
            $evidence = null;
            if ($evidenceContract !== []) {
                if ($this->agentId === null || $this->agentVersion === null) {
                    throw new LocalBuildFailedException('artifact_build_failed', 'Agent identity/version is unavailable for required release evidence.');
                }
                $evidence = new ExactCommitEvidence($evidenceContract, $projectKey, $jobId, $commitHash, $branch, $this->agentId, $this->agentVersion);
                $evidence->verifySource($workspace, $commitHash);
            }

            $applicationDirectory = ApplicationRoot::resolve($workspace->projectDir(), $this->buildProfiles[$projectKey]['application_root'] ?? $applicationRoot);
            $this->logger->info("Artifact {$jobId}: local build started.");
            $buildResult = $this->buildRunner->run($applicationDirectory, $onTick);
            $this->logger->info("Artifact {$jobId}: local build completed for {$commitHash}: " . (empty($buildResult['log']) ? 'nothing to build' : implode(' && ', $buildResult['log'])));

            $this->logger->info("Artifact {$jobId}: artifact creation started.");
            $archive = $this->builder->build(
                $applicationDirectory,
                $workspace->root(),
                $prepared['commitTimestamp'],
                $buildResult,
                function (string $stage) use ($jobId, $onTick): void {
                    $this->logger->info("Artifact {$jobId}: {$stage}.");
                    if ($onTick !== null) {
                        $onTick();
                    }
                },
                [
                    'project_key' => $projectKey,
                    'commit_sha' => $commitHash,
                    'branch' => $branch,
                    'agent_version' => $this->agentVersion ?? 'unknown',
                    'source_paths' => self::sourcePathsForApplicationRoot($prepared['sourcePaths'] ?? [], $this->buildProfiles[$projectKey]['application_root'] ?? $applicationRoot),
                    'dependency_locks' => $prepared['dependencyLocks'] ?? [],
                    'dependency_pinning_required' => ($prepared['dependencyLocks'] ?? []) !== [],
                ],
            );
            $archivePath = $archive['path'];
            $evidence?->verifyBuildAndManifest($applicationDirectory . '/.deployment/release-manifest.json', $buildResult);
            $this->logger->info("Artifact {$jobId}: artifact creation completed.");

            $createResponse = $this->retryHub(fn () => $this->client->request('POST', '/api/local-agent/artifacts', [
                'project_key' => $projectKey,
                'commit_hash' => $commitHash,
                'branch' => $branch,
                'checksum_sha256' => $archive['checksum'],
                'size_bytes' => $archive['size'],
                'required_paths' => $archive['requiredPaths'],
                'publish_job_id' => $jobId,
                'file_manifest_hash' => $archive['file_manifest_hash'] ?? null,
                'file_manifest_entry_count' => $archive['file_manifest_entry_count'] ?? null,
                'file_manifest_total_size' => $archive['file_manifest_total_size'] ?? null,
            ]));

            if ($createResponse['status'] !== 201) {
                $message = $createResponse['body']['message'] ?? "HTTP {$createResponse['status']}";

                return ['succeeded' => false, 'message' => "Hub rejected artifact metadata: {$message}", 'failureCode' => 'artifact_upload_failed'];
            }

            $artifactId = $createResponse['body']['artifact_id'] ?? null;
            if (!is_string($artifactId) || $artifactId === '') {
                return ['succeeded' => false, 'message' => 'Hub accepted artifact metadata but returned no artifact_id.', 'failureCode' => 'artifact_upload_failed'];
            }

            $fileSize = filesize($archivePath);
            if ($fileSize === false) {
                return ['succeeded' => false, 'message' => "Could not stat the assembled artifact at {$archivePath}.", 'failureCode' => 'artifact_build_failed'];
            }

            $this->logger->info("Artifact {$jobId}: upload started ({$archive['size']} bytes).");

            if ($fileSize <= self::CHUNK_SIZE_BYTES) {
                $contents = file_get_contents($archivePath);
                if ($contents === false) {
                    return ['succeeded' => false, 'message' => "Could not read the assembled artifact back from {$archivePath}.", 'failureCode' => 'artifact_build_failed'];
                }
                $uploadResponse = $this->retryHub(fn () => $this->client->uploadRawBody(
                    'POST',
                    "/api/local-agent/artifacts/{$artifactId}/content",
                    $contents,
                    $onTick
                ));
            } else {
                $totalChunks = (int) ceil($fileSize / self::CHUNK_SIZE_BYTES);
                $handle = fopen($archivePath, 'rb');
                if ($handle === false) {
                    return ['succeeded' => false, 'message' => "Could not open the assembled artifact at {$archivePath} for chunked upload.", 'failureCode' => 'artifact_build_failed'];
                }

                $uploadResponse = ['status' => 500, 'body' => ['message' => 'No chunks uploaded.']];
                try {
                    for ($chunkIndex = 0; $chunkIndex < $totalChunks; $chunkIndex++) {
                        $chunkBytes = fread($handle, self::CHUNK_SIZE_BYTES);
                        if ($chunkBytes === false || $chunkBytes === '') {
                            return ['succeeded' => false, 'message' => "Unexpected EOF reading artifact chunk {$chunkIndex}/{$totalChunks} from {$archivePath}.", 'failureCode' => 'artifact_build_failed'];
                        }
                        $uploadResponse = $this->retryHub(fn () => $this->client->uploadRawBody(
                            'POST',
                            "/api/local-agent/artifacts/{$artifactId}/content",
                            $chunkBytes,
                            $onTick,
                            [
                                "X-Artifact-Chunk-Index: {$chunkIndex}",
                                "X-Artifact-Total-Chunks: {$totalChunks}",
                            ]
                        ));
                        if ($uploadResponse['status'] !== 200) {
                            break;
                        }
                    }
                } finally {
                    fclose($handle);
                }
            }

            if ($uploadResponse['status'] !== 200) {
                $body = is_array($uploadResponse['body'] ?? null) ? $uploadResponse['body'] : [];
                $message = $body['message'] ?? "HTTP {$uploadResponse['status']}";
                if (isset($body['post_max_size']) || isset($body['content_length'])) {
                    $message .= sprintf(
                        ' [content_length=%s, received_bytes=%s, post_max_size=%s, upload_max_filesize=%s]',
                        (string) ($body['content_length'] ?? 'n/a'),
                        (string) ($body['received_bytes'] ?? 'n/a'),
                        (string) ($body['post_max_size'] ?? 'n/a'),
                        (string) ($body['upload_max_filesize'] ?? 'n/a'),
                    );
                }
                // The Hub's own defense-in-depth content validation
                // (ArtifactService::validateArchiveContents()) reports a
                // specific `reason` for a missing-vendor/missing-build
                // rejection — surfaced as the matching, more useful
                // failure_code instead of the generic upload-failed one.
                $failureCode = match ($body['reason'] ?? null) {
                    'missing_vendor' => 'artifact_missing_vendor',
                    'missing_build' => 'artifact_missing_build',
                    default => 'artifact_upload_failed',
                };

                return ['succeeded' => false, 'message' => "Hub rejected artifact content: {$message}", 'failureCode' => $failureCode];
            }

            $this->logger->info("Artifact {$jobId}: upload completed.");
            $this->logger->info("Artifact uploaded for commit {$commitHash} ({$archive['size']} bytes, checksum {$archive['checksum']}).");

            return ['succeeded' => true, 'message' => "Uploaded ({$archive['size']} bytes).", 'failureCode' => null, 'evidence' => $evidence?->finish()];
        } catch (LocalBuildFailedException $e) {
            $this->logger->error("Local build/artifact failed for commit {$commitHash} [{$e->failureCode}]: " . $e->getMessage());

            return ['succeeded' => false, 'message' => $e->getMessage(), 'failureCode' => $e->failureCode];
        } catch (\Throwable $e) {
            $this->logger->error("Artifact build/upload failed for commit {$commitHash}: " . $e->getMessage());

            return ['succeeded' => false, 'message' => $e->getMessage(), 'failureCode' => 'artifact_build_failed'];
        } finally {
            $workspace?->cleanup($this->logger);
            if ($archivePath !== null) {
                @unlink($archivePath);
            }
        }
    }

    /** @param array<int, string> $sourcePaths @return array<int, string> */
    private static function sourcePathsForApplicationRoot(array $sourcePaths, string $applicationRoot): array
    {
        $root = trim(str_replace('\\', '/', $applicationRoot), '/');
        if ($root === '' || $root === '.') {
            return array_values($sourcePaths);
        }

        $prefix = $root . '/';
        $relative = [];
        foreach ($sourcePaths as $path) {
            $path = str_replace('\\', '/', $path);
            if (str_starts_with($path, $prefix)) {
                $relative[] = substr($path, strlen($prefix));
            }
        }

        return array_values($relative);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function retryHub(callable $operation): array
    {
        $policy = $this->retryPolicy ?? new RetryPolicy();
        return $policy->run(function () use ($operation): array {
            try { $response = $operation(); } catch (\RuntimeException $e) { throw new RetryableHubException('transient transport failure'); }
            if (RetryPolicy::isRetryableStatus($response['status'])) throw new RetryableHubException('HTTP ' . $response['status']);
            return $response;
        });
    }
}
