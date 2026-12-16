<?php

namespace App\Mcp;

use App\Domain\Identity\CatalogueOAuth;
use App\Http\Middleware\RequireCatalogueApiScope;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthGrant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class CatalogueTool
{
    private string $name;

    private string $title;

    private string $description;

    public function __construct(private readonly array $definition)
    {
        $this->name = $definition['name'];
        $this->title = str_replace('_', ' ', ucfirst($definition['name']));
        $this->description = $definition['description'];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function toArray(): array
    {
        $security = [['type' => 'oauth2', 'scopes' => [$this->definition['scope']]]];

        return [
            'name' => $this->name, 'title' => $this->title, 'description' => $this->description,
            'inputSchema' => [
                'type' => 'object', 'properties' => $this->definition['properties'] ?: (object) [],
                'required' => $this->definition['required'], 'additionalProperties' => false,
            ],
            'annotations' => [
                'readOnlyHint' => ! $this->definition['write'], 'destructiveHint' => in_array($this->definition['action'], ['cancel', 'cancelReview'], true),
                'idempotentHint' => $this->definition['idempotent'], 'openWorldHint' => $this->definition['openWorld'],
            ],
            'securitySchemes' => $security, '_meta' => ['securitySchemes' => $security],
        ];
    }

    public function handle(HttpRequest $outer, array $arguments): array
    {
        try {
            if (array_diff(array_keys($arguments), array_keys($this->definition['properties'])) !== []) {
                return $this->failure(422, 'Only the documented tool arguments are accepted.');
            }
            $rules = [];
            foreach ($this->definition['required'] as $field) {
                $rules[$field] = ['required'];
            }
            foreach ($this->definition['path'] as $field) {
                $rules[$field] = ['required', 'uuid'];
            }
            if (array_key_exists('submission_key', $this->definition['properties'])) {
                $rules['submission_key'] = ['required', 'uuid'];
            }
            Validator::make($arguments, $rules)->validate();
            $parameters = [];
            foreach ($this->definition['path'] as $field) {
                $parameters[$field] = $arguments[$field];
                unset($arguments[$field]);
            }
            $submission = $arguments['submission_key'] ?? null;
            unset($arguments['submission_key']);
            // This is an in-process request object, not an HTTP request or an ambient guard change.
            $inner = HttpRequest::create('/mcp/catalogue/tool', $this->definition['write'] ? 'POST' : 'GET', $arguments);
            $inner->headers->set('Accept', 'application/json');
            if ($submission !== null) {
                $inner->headers->set('Idempotency-Key', $submission);
            }
            $inner->attributes->set('catalogue_api_token', $outer->attributes->get('catalogue_api_token'));
            $inner->attributes->set('catalogue_oauth_resource', $outer->attributes->get('catalogue_oauth_resource'));
            $inner->setUserResolver(fn () => $outer->user());
            $response = app(RequireCatalogueApiScope::class)->handle($inner,
                fn (HttpRequest $authorized): JsonResponse => app()->call(
                    [app($this->definition['controller']), $this->definition['action']], ['request' => $authorized, ...$parameters],
                ), $this->definition['scope']);
            $payload = $response->getData(true);
            if (isset($payload['meta']['current_page'], $payload['meta']['last_page'])) {
                // HTTP pagination links would point at the outer JSON-RPC URL. Tools continue by page argument.
                unset($payload['links']);
                $current = (int) $payload['meta']['current_page'];
                $last = (int) $payload['meta']['last_page'];
                $payload['meta']['next_page'] = $current < $last ? $current + 1 : null;
                $payload['meta']['previous_page'] = $current > 1 ? $current - 1 : null;
            }

            return $this->content($payload === [] ? ['ok' => true] : $payload);
        } catch (ValidationException $exception) {
            return $this->failure(422, 'The submitted data is invalid.', $exception->errors());
        } catch (ModelNotFoundException) {
            return $this->failure(404, 'The requested resource was not found.');
        } catch (AuthorizationException) {
            return $this->failure(403, 'This request is not permitted for your account and credential.');
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();
            $token = isset($inner) ? $inner->attributes->get('catalogue_api_token') : null;
            $requiredScope = isset($inner) ? $inner->attributes->get('catalogue_required_scope', $this->definition['scope']) : $this->definition['scope'];
            if ($status === 403 && $token instanceof CatalogueApiToken && $token->oauth_grant_id !== null
                && ! $token->permits($requiredScope)) {
                $grant = CatalogueOAuthGrant::query()->with('client')->find($token->oauth_grant_id);
                if ($grant !== null && $grant->isActive() && in_array($requiredScope, $grant->client?->scopes ?? [], true)) {
                    return $this->failure(403, 'Authorize the additional permission to use this tool.', scope: $requiredScope);
                }
            }

            return $this->failure($status, match ($status) {
                401 => 'The catalogue connection must be authorized again.',
                403 => 'This request is not permitted for your account and credential.',
                404 => 'The requested resource was not found.',
                409 => 'The request conflicts with its submission key or current state.',
                429 => 'The request exceeds an account or provider limit.',
                default => 'The catalogue could not accept this request.',
            });
        } catch (Throwable $exception) {
            Log::error('Catalogue MCP tool failed.', ['request_id' => $outer->attributes->get('catalogue_api_request_id'), 'exception_type' => $exception::class]);

            return $this->failure(500, 'The catalogue tool could not complete this request.');
        }
    }

    private function failure(int $status, string $message, array $errors = [], ?string $scope = null): array
    {
        $result = $this->content([
            'status' => $status, 'message' => $message, ...($errors === [] ? [] : ['errors' => $errors]),
        ], true);
        if ($status === 401) {
            $result['_meta']['mcp/www_authenticate'] = [CatalogueOAuth::challenge($this->definition['scope'])];
        }

        if ($scope !== null) {
            $result['_meta']['mcp/www_authenticate'] = [CatalogueOAuth::challenge($scope, 'insufficient_scope')];
        }

        return $result;
    }

    private function content(array $payload, bool $error = false): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]],
            'structuredContent' => $payload, 'isError' => $error,
        ];
    }
}
