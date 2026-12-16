<?php

namespace App\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JsonException;
use stdClass;

/** Stateless JSON responses over Streamable HTTP; no outbound MCP client or session transport. */
final class CatalogueServer
{
    public const VERSIONS = ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'];

    public const INFO = ['name' => 'OpenQuizz catalogue', 'version' => '1.1.0'];

    private const INSTRUCTIONS = 'Use account-scoped tools to inspect accessible catalogue questions, stage AI-generated questions and request review. Recording review intent does not start processing. Explicit review starts and illustration generation use the configured paid review allowance and require reviews:write. Review results are proposals; human acceptance in the web interface creates a private catalogue revision. Global publication has a separate human approval. Reuse a UUID submission_key only when retrying the same operation. Native generation uses the configured paid AI allowance. Never claim a staged question or an AI proposal has been verified, accepted or published.';

    public function handle(Request $request): JsonResponse|Response
    {
        if (! $request->isMethod('POST')) {
            return response('', 405, ['Allow' => 'POST']);
        }
        $accept = $request->getAcceptableContentTypes();
        if (! in_array('application/json', $accept, true) || ! in_array('text/event-stream', $accept, true)) {
            return $this->error(null, -32600, 'Accept must include application/json and text/event-stream.', 406);
        }
        try {
            $message = json_decode($request->getContent(), false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->error(null, -32700, 'Invalid JSON.');
        }
        if (! $message instanceof stdClass || ($message->jsonrpc ?? null) !== '2.0'
            || ! is_string($message->method ?? null) || $message->method === '' || strlen($message->method) > 128
            || (property_exists($message, 'params') && ! $message->params instanceof stdClass)
            || property_exists($message, 'result') || property_exists($message, 'error')) {
            return $this->error(null, -32600, 'Invalid JSON-RPC request.');
        }
        $hasId = property_exists($message, 'id');
        $id = $hasId ? $message->id : null;
        if ($hasId && ! is_string($id) && ! is_int($id)) {
            return $this->error(null, -32600, 'Request IDs must be strings or integers.');
        }
        $params = $message->params ?? new stdClass;
        $meta = $params->_meta ?? null;
        $headerVersion = $request->header('MCP-Protocol-Version');
        $bodyVersion = $meta instanceof stdClass ? ($meta->{'io.modelcontextprotocol/protocolVersion'} ?? null) : null;
        $version = $bodyVersion ?? $headerVersion ?? '2025-03-26';
        if (! is_string($version)) {
            return $this->error($id, -32602, 'Invalid protocol version.');
        }
        $modern = $bodyVersion !== null || $version === '2026-07-28';
        if ($message->method !== 'initialize' && ! in_array($version, self::VERSIONS, true)) {
            return $this->error($id, -32022, 'Unsupported protocol version', data: ['supported' => self::VERSIONS, 'requested' => $version]);
        }
        if ($modern) {
            if ($headerVersion !== $bodyVersion || $request->header('Mcp-Method') !== $message->method
                || ($message->method === 'tools/call' && $this->decodeName($request->header('Mcp-Name')) !== ($params->name ?? null))) {
                return $this->error($id, -32020, 'Required MCP headers are missing or do not match the request.');
            }
            if (! $meta instanceof stdClass || ! ($meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null) instanceof stdClass) {
                return $this->error($id, -32602, 'Client capabilities metadata is required.');
            }
            $info = $meta->{'io.modelcontextprotocol/clientInfo'} ?? null;
            if ($info !== null && (! $info instanceof stdClass || ! is_string($info->name ?? null) || ! is_string($info->version ?? null))) {
                return $this->error($id, -32602, 'Client information metadata is invalid.');
            }
        }
        if (! $hasId) {
            // Notifications never dispatch tools or perform writes.
            return ! $modern && in_array($message->method, ['notifications/initialized', 'notifications/cancelled'], true)
                ? response('', 202) : $this->error(null, -32600, 'Unsupported notification.');
        }
        if ($message->method === 'initialize') {
            if ($modern || ! is_string($params->protocolVersion ?? null) || ! ($params->capabilities ?? null) instanceof stdClass
                || ! ($params->clientInfo ?? null) instanceof stdClass || ! is_string($params->clientInfo->name ?? null)
                || ! is_string($params->clientInfo->version ?? null)) {
                return $this->error($id, -32602, 'Invalid initialization parameters.');
            }
            $negotiated = in_array($params->protocolVersion, array_slice(self::VERSIONS, 1), true) ? $params->protocolVersion : '2025-11-25';

            return $this->result($id, [
                'protocolVersion' => $negotiated, 'serverInfo' => self::INFO,
                'capabilities' => ['tools' => ['listChanged' => false]], 'instructions' => self::INSTRUCTIONS,
            ], false);
        }
        if ($message->method === 'server/discover' && $modern) {
            return $this->result($id, ['supportedVersions' => self::VERSIONS,
                'capabilities' => ['tools' => ['listChanged' => false]], 'instructions' => self::INSTRUCTIONS], true);
        }
        if ($message->method === 'ping') {
            return $this->result($id, [], $modern);
        }
        $tools = array_map(fn (array $definition): CatalogueTool => new CatalogueTool($definition), CatalogueTools::definitions());
        if ($message->method === 'tools/list') {
            if (isset($params->cursor)) {
                return $this->error($id, -32602, 'This tool list has no continuation cursor.');
            }

            return $this->result($id, ['tools' => array_map(fn (CatalogueTool $tool): array => $tool->toArray(), $tools)], $modern);
        }
        if ($message->method === 'tools/call') {
            if (! is_string($params->name ?? null) || (property_exists($params, 'arguments') && ! $params->arguments instanceof stdClass)) {
                return $this->error($id, -32602, 'A tool name and object arguments are required.');
            }
            foreach ($tools as $tool) {
                if ($tool->name() === $params->name) {
                    $arguments = json_decode(json_encode($params->arguments ?? new stdClass, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

                    return $this->result($id, $tool->handle($request, $arguments), $modern);
                }
            }

            return $this->error($id, -32602, 'The requested tool does not exist.');
        }

        return $this->error($id, -32601, 'Method not found.', 404);
    }

    private function result(string|int $id, array $result, bool $modern): JsonResponse
    {
        if ($modern) {
            $result['resultType'] = 'complete';
            $result['_meta']['io.modelcontextprotocol/serverInfo'] = self::INFO;
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?: (object) []]);
    }

    private function error(string|int|null $id, int $code, string $message, int $status = 400, ?array $data = null): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => [
            'code' => $code, 'message' => $message, ...($data === null ? [] : ['data' => $data]),
        ]], $status);
    }

    private function decodeName(?string $header): ?string
    {
        if ($header === null || strlen($header) > 1024 || preg_match('/[^\x20-\x7e]/', $header)) {
            return null;
        }
        if (str_starts_with($header, '=?base64?') && str_ends_with($header, '?=')) {
            $decoded = base64_decode(substr($header, 9, -2), true);

            return is_string($decoded) ? $decoded : null;
        }

        return trim($header) === $header ? $header : null;
    }
}
