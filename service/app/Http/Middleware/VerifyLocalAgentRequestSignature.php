<?php

namespace App\Http\Middleware;

use App\Models\AuditLogEntry;
use App\Models\LocalAgent;
use App\Models\LocalAgentRequestNonce;
use App\Services\Security\AgentCredentialService;
use App\Services\Security\RequestSigner;
use App\Support\Database\ConcurrencyRetry;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 5: authenticates every inbound Local Agent call, using the exact
 * same three-part scheme as VerifyAgentRequestSignature (bearer token +
 * HMAC signature + timestamp/nonce replay protection, via the same
 * RequestSigner class) but resolving identity only against LocalAgent —
 * deliberately a separate middleware/nonce table rather than a third
 * branch inside VerifyAgentRequestSignature, so this new, less-proven
 * code path can never affect the already-hardened production Agent
 * Protocol.
 */
class VerifyLocalAgentRequestSignature
{
    private const MAX_CLOCK_SKEW_SECONDS = 300;
    private const MAX_CONTENT_UPLOAD_SKEW_SECONDS = 1800;

    public function __construct(
        private readonly RequestSigner $signer,
        private readonly AgentCredentialService $credentials,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $publicId = $request->header('X-Deployment-Local-Agent-Id');
        $timestamp = $request->header('X-Deployment-Timestamp');
        $nonce = $request->header('X-Deployment-Nonce');
        $signature = $request->header('X-Deployment-Signature');

        if (!$token || !$publicId || !$timestamp || !$nonce || !$signature) {
            return $this->reject($request, null, 'missing_auth_headers');
        }

        $isContentUpload = $request->is('api/local-agent/artifacts/*/content');
        $maxSkew = $isContentUpload ? self::MAX_CONTENT_UPLOAD_SKEW_SECONDS : self::MAX_CLOCK_SKEW_SECONDS;

        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $maxSkew) {
            return $this->reject($request, $publicId, 'stale_or_invalid_timestamp');
        }

        $agent = LocalAgent::where('public_id', $publicId)->first();

        if (!$agent) {
            return $this->reject($request, $publicId, 'unknown_local_agent');
        }

        if (!$agent->isApproved()) {
            return $this->reject($request, $agent->public_id, 'local_agent_not_approved');
        }

        if (!$this->credentials->verifyToken($token, (string) $agent->agent_token_hash)) {
            return $this->reject($request, $agent->public_id, 'invalid_token');
        }

        $tempFile = null;
        if ($isContentUpload) {
            $tempFile = tempnam(sys_get_temp_dir(), 'hub_art_up_');
            $tempHandle = $tempFile !== false ? fopen($tempFile, 'wb') : false;
            if ($tempFile === false || $tempHandle === false) {
                if (is_string($tempFile) && file_exists($tempFile)) {
                    @unlink($tempFile);
                }

                return response()->json([
                    'message' => 'Hub could not allocate a temporary file for artifact upload.',
                ], 500);
            }

            $hashCtx = hash_init('sha256');
            $totalBytes = 0;
            $stream = $request->getContent(true);

            if (is_resource($stream)) {
                $emptyReads = 0;
                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk === '') {
                        if (++$emptyReads > 5) {
                            break;
                        }
                        continue;
                    }
                    $emptyReads = 0;
                    hash_update($hashCtx, $chunk);
                    fwrite($tempHandle, $chunk);
                    $totalBytes += strlen($chunk);
                }
                fclose($stream);
            }
            fclose($tempHandle);
            $bodyHash = hash_final($hashCtx);

            $contentLength = (int) $request->header('Content-Length', 0);
            if ($contentLength > 0 && $totalBytes === 0) {
                @unlink($tempFile);
                $diagnostics = $this->uploadLimitDiagnostics($contentLength, $totalBytes);
                AuditLogEntry::record(
                    actorType: AuditLogEntry::ACTOR_AGENT,
                    actorIdentifier: $agent->public_id,
                    action: 'local_agent.payload_truncated',
                    metadata: array_merge(['path' => $request->path()], $diagnostics),
                    ipAddress: $request->ip(),
                );

                return response()->json(array_merge([
                    'message' => 'Request body was empty despite non-zero Content-Length; check server post_max_size / upload limits.',
                ], $diagnostics), 413);
            }

            if ($contentLength > 0 && $totalBytes < $contentLength) {
                @unlink($tempFile);
                $diagnostics = $this->uploadLimitDiagnostics($contentLength, $totalBytes);
                AuditLogEntry::record(
                    actorType: AuditLogEntry::ACTOR_AGENT,
                    actorIdentifier: $agent->public_id,
                    action: 'local_agent.payload_truncated',
                    metadata: array_merge(['path' => $request->path()], $diagnostics),
                    ipAddress: $request->ip(),
                );

                return response()->json(array_merge([
                    'message' => 'Request body was truncated before reaching the Hub; check server post_max_size / client_max_body_size / upload limits.',
                ], $diagnostics), 413);
            }

            $valid = $this->signer->verifyWithBodyHash(
                $request->method(),
                '/' . ltrim($request->path(), '/'),
                $timestamp,
                $nonce,
                $bodyHash,
                (string) $agent->signing_secret,
                $signature,
            );

            if (!$valid) {
                @unlink($tempFile);

                return $this->reject($request, $agent->public_id, 'invalid_signature');
            }

            $request->attributes->set('uploaded_temp_file', $tempFile);
            $request->attributes->set('uploaded_temp_file_hash', $bodyHash);
            $request->attributes->set('uploaded_temp_file_size', $totalBytes);
        } else {
            $rawBody = $request->getContent();
            $contentLength = (int) $request->header('Content-Length', 0);
            if ($contentLength > 0 && $rawBody === '') {
                $diagnostics = $this->uploadLimitDiagnostics($contentLength, 0);
                AuditLogEntry::record(
                    actorType: AuditLogEntry::ACTOR_AGENT,
                    actorIdentifier: $agent->public_id,
                    action: 'local_agent.payload_truncated',
                    metadata: array_merge(['path' => $request->path()], $diagnostics),
                    ipAddress: $request->ip(),
                );

                return response()->json(array_merge([
                    'message' => 'Request body was empty despite non-zero Content-Length; check server post_max_size / upload limits.',
                ], $diagnostics), 413);
            }
            $valid = $this->signer->verify(
                $request->method(),
                '/' . ltrim($request->path(), '/'),
                $timestamp,
                $nonce,
                $rawBody,
                (string) $agent->signing_secret,
                $signature,
            );

            if (!$valid) {
                return $this->reject($request, $agent->public_id, 'invalid_signature');
            }
        }

        if (!$this->consumeNonce($agent->id, $nonce)) {
            if ($tempFile && file_exists($tempFile)) {
                @unlink($tempFile);
            }

            return $this->reject($request, $agent->public_id, 'replayed_nonce');
        }

        try {
            $agent->forceFill(['last_seen_at' => now()])->saveQuietly();
            $request->attributes->set('deployment_local_agent', $agent);

            return $next($request);
        } finally {
            $cleanupFile = $request->attributes->get('uploaded_temp_file');
            if ($cleanupFile && file_exists($cleanupFile)) {
                @unlink($cleanupFile);
            }
        }
    }

    private function consumeNonce(int $localAgentId, string $nonce): bool
    {
        try {
            ConcurrencyRetry::run(function () use ($localAgentId, $nonce): void {
                LocalAgentRequestNonce::create([
                    'local_agent_id' => $localAgentId,
                    'nonce' => $nonce,
                ]);
            });

            return true;
        } catch (QueryException) {
            // Unique (local_agent_id, nonce) violation: this nonce was already used.
            return false;
        }
    }

    private function reject(Request $request, ?string $localAgentPublicId, string $reason): Response
    {
        AuditLogEntry::record(
            actorType: AuditLogEntry::ACTOR_AGENT,
            actorIdentifier: $localAgentPublicId,
            action: 'local_agent.auth_rejected',
            metadata: ['reason' => $reason, 'path' => $request->path()],
            ipAddress: $request->ip(),
        );

        return response()->json(['message' => 'Unauthorized'], 401);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadLimitDiagnostics(int $contentLength, int $receivedBytes): array
    {
        return [
            'content_length'      => $contentLength,
            'received_bytes'      => $receivedBytes,
            'post_max_size'       => (string) (ini_get('post_max_size') ?: 'unknown'),
            'upload_max_filesize' => (string) (ini_get('upload_max_filesize') ?: 'unknown'),
        ];
    }
}
