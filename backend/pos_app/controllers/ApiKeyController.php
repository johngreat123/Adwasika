<?php
/**
 * Enterprise API keys (Section 3A.3). The full key is returned ONCE on creation.
 */

declare(strict_types=1);

final class ApiKeyController extends Controller
{
    public function index(Request $req): Response
    {
        return $this->ok([
            'keys'   => ApiKeyService::list($this->ctx($req)),
            'scopes' => array_map(static fn (string $s, array $p): array => ['key' => $s, 'permissions' => $p],
                array_keys(ApiKeyService::SCOPES), array_values(ApiKeyService::SCOPES)),
        ]);
    }

    public function store(Request $req): Response
    {
        $r = ApiKeyService::create($this->ctx($req), $req->json());
        return $this->created($req, $r, 'api_key', (int) $r['api_key']['id'], 'API key created. Copy it now — it will not be shown again.');
    }

    public function destroy(Request $req): Response
    {
        $id = $req->paramInt('id');
        $r = ApiKeyService::revoke($this->ctx($req), $id);
        $this->resource($req, 'api_key', $id);
        return $this->ok($r, 'API key revoked');
    }
}
