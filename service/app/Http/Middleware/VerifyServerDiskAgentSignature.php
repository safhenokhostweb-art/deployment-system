<?php

namespace App\Http\Middleware;

use App\Models\AuditLogEntry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Authenticates inbound Server Disk Audit/Cleanup requests from saas-platform.
 *
 * Signature scheme (matching saas-platform's RemoteAgentClient):
 *   Headers:
 *     X-Agent-Timestamp — Unix timestamp (seconds)
 *     X-Agent-Signature — hex HMAC-SHA256 of "{METHOD}.{path}.{timestamp}.{rawBody}"
 */
class VerifyServerDiskAgentSignature
{
    private const MAX_CLOCK_SKEW_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = trim((string) config('deployment.server_disk_agent.secret', ''));
        if ($secret === '') {
            return $this->reject($request, 'server_disk_agent_not_configured', 'Server disk agent secret is not configured.');
        }

        $timestamp = (string) $request->header('X-Agent-Timestamp', '');
        $signature = (string) $request->header('X-Agent-Signature', '');

        if ($timestamp === '' || $signature === '') {
            return $this->reject($request, 'missing_auth_headers', 'Missing X-Agent-Timestamp or X-Agent-Signature header.');
        }

        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            return $this->reject($request, 'stale_or_invalid_timestamp', 'Request timestamp is missing, malformed, or outside the 300s window.');
        }

        $method = strtoupper($request->method());
        $rawBody = $request->getContent();
        $fullPath = '/' . ltrim($request->path(), '/');
        $agentPath = (string) preg_replace('#^/api(?=/agent/)#', '', $fullPath);

        $expectedAgent = hash_hmac('sha256', implode('.', [$method, $agentPath, $timestamp, $rawBody]), $secret);
        $expectedFull = hash_hmac('sha256', implode('.', [$method, $fullPath, $timestamp, $rawBody]), $secret);

        if (!hash_equals($expectedAgent, $signature) && !hash_equals($expectedFull, $signature)) {
            return $this->reject($request, 'invalid_signature', 'HMAC signature verification failed.');
        }

        return $next($request);
    }

    private function reject(Request $request, string $reason, string $message): Response
    {
        try {
            AuditLogEntry::record(
                actorType: AuditLogEntry::ACTOR_AGENT,
                actorIdentifier: 'server-disk-agent',
                action: 'server_disk_agent.auth_rejected',
                metadata: [
                    'reason' => $reason,
                    'path' => $request->path(),
                ],
                ipAddress: $request->ip(),
            );
        } catch (Throwable) {
            // Never let audit logging mask an auth rejection.
        }

        return response()->json([
            'ok' => false,
            'error' => $reason,
            'message' => $message,
        ], 401);
    }
}
