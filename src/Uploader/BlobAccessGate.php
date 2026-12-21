<?php

declare(strict_types=1);

namespace Glueful\Uploader;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Helpers\Utils;
use Glueful\Http\Response;
use Glueful\Support\SignedUrl;
use Glueful\Uploader\Contracts\BlobAccessContext;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobAction;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who may reach a blob: the uploads.access mode, the signed-URL check, the visibility gate,
 * and whether an answer is one an anonymous visitor would also get (so it may be cached
 * publicly).
 *
 * @internal Used by {@see \Glueful\Controllers\UploadController}.
 */
final class BlobAccessGate
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly BlobAccessPolicy $accessPolicy,
    ) {
    }

    public function requiresAuthFor(string $action): bool
    {
        $access = $this->getConfig('uploads.access', 'private');
        $access = is_string($access) ? strtolower($access) : $access;

        // Private mode: auth required for everything
        if ($access === 'private' || $access === true || $access === 1 || $access === 'true') {
            return true;
        }

        // Upload-only mode: auth required for upload and delete, not retrieval
        if ($access === 'upload_only') {
            return in_array($action, ['upload', 'delete'], true);
        }

        // Public mode: no auth required
        return false;
    }

    public function authenticatedUserUuid(): ?string
    {
        $user = Utils::getUser();
        $uuid = is_array($user) ? ($user['uuid'] ?? null) : null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * Whether a blob's answer is one an anonymous, unsigned visitor would also get.
     *
     * @param array<string, mixed> $blob
     */
    public function isShareable(array $blob, bool $signatureValid, bool $allowed): bool
    {
        $anonymous = $this->authenticatedUserUuid() === null && !$signatureValid;

        return (string) ($blob['visibility'] ?? 'private') === 'public'
            && !$this->requiresAuthFor('retrieve')
            && ($anonymous ? $allowed : $this->accessPolicy->authorizeAccess(
                $blob,
                new BlobAccessContext(BlobAction::VIEW, null, false),
            ));
    }

    /**
     * Check blob access based on visibility, auth, and signed URL.
     *
     * @param array<string, mixed> $blob
     * @return Response|null Null if access allowed, Response if denied
     */
    public function checkBlobAccess(Request $request, array $blob, bool $signatureValid): ?Response
    {
        $visibility = (string) ($blob['visibility'] ?? 'private');
        // Public blobs are accessible only when retrieval is not globally auth-gated.
        if ($visibility === 'public' && !$this->requiresAuthFor('retrieve')) {
            return null;
        }

        // Check if user is authenticated
        if (Utils::getUser() !== null) {
            return null;
        }

        // Check for valid signed URL
        if ($signatureValid) {
            return null;
        }

        // For private visibility or private global access, auth is required
        if ($visibility === 'private' || $this->requiresAuthFor('retrieve')) {
            return Response::unauthorized('Authentication required');
        }

        return null;
    }

    /**
     * Check if the request has a valid signed URL signature.
     */
    public function hasValidSignature(Request $request): bool
    {
        if (!(bool) $this->getConfig('uploads.signed_urls.enabled', true)) {
            return false;
        }

        $expires = $request->query->get('expires');
        $signature = $request->query->get('signature');

        if ($expires === null || $signature === null) {
            return false;
        }

        $path = $request->getPathInfo();
        $params = $request->query->all();

        try {
            $signer = SignedUrl::make($this->context);
        } catch (\RuntimeException) {
            // Without a signing secret there are no valid links.
            return false;
        }

        return $signer->validateParams($path, $params);
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        return config($this->context, $key, $default);
    }
}
