<?php

declare(strict_types=1);

namespace Glueful\Logging;

use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;

/**
 * The `user_id` a log record is tagged with: the identity the authentication middleware has
 * already put on the current request, and nothing else.
 *
 * Passive on purpose. It never authenticates, validates a token or builds an auth service: a log
 * line must not do the work a request skipped (a public route, or a request rejected before
 * authentication), and it runs on every record. A request that hasn't been authenticated logs no
 * `user_id`, even when it carries a bearer token.
 *
 * Reads `auth.user` (a {@see UserIdentity}), then the legacy `user` attribute (an object with an
 * id accessor, or the user array the auth middleware stores).
 */
final class RequestUserIdResolver
{
    public function __construct(private ApplicationContext $context)
    {
    }

    public function __invoke(): ?string
    {
        try {
            if (!$this->context->hasContainer()) {
                return null;
            }
            $container = $this->context->getContainer();
            if (!$container->has('request')) {
                return null;
            }
            $request = $container->get('request');
            if (!is_object($request) || !property_exists($request, 'attributes')) {
                return null;
            }
            $attributes = $request->attributes;

            $identity = $attributes->get('auth.user');
            if ($identity instanceof UserIdentity) {
                return $identity->uuid() !== '' ? $identity->uuid() : null;
            }

            return self::idOf($attributes->get('user'));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function idOf(mixed $user): ?string
    {
        if (is_array($user)) {
            foreach (['uuid', 'id'] as $key) {
                if (isset($user[$key]) && is_scalar($user[$key]) && (string) $user[$key] !== '') {
                    return (string) $user[$key];
                }
            }
            return null;
        }
        if (!is_object($user)) {
            return null;
        }
        $ids = [
            method_exists($user, 'getId') ? $user->getId() : null,
            method_exists($user, 'id') ? $user->id() : null,
            method_exists($user, 'getUuid') ? $user->getUuid() : null,
            method_exists($user, 'uuid') ? $user->uuid() : null,
        ];
        foreach ($ids as $id) {
            if (is_scalar($id) && (string) $id !== '') {
                return (string) $id;
            }
        }
        return null;
    }
}
