<?php

declare(strict_types=1);

namespace Glueful\Routing\Internal;

use Glueful\Http\Contracts\HasResponseMessage;
use Glueful\Http\Contracts\ResponseData;
use Glueful\Http\Resources\JsonResource;
use Glueful\Http\Resources\PaginatedResourceResponse;
use Glueful\Http\Resources\ResourceCollection;
use Glueful\Http\Response as ApiResponse;
use Glueful\Http\Responses\CollectionResponse;
use Glueful\Http\Responses\PaginatedResponse;
use Glueful\Serialization\ResponseDataSerializer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a handler's return value into a Response: ResponseData DTOs, collections and
 * paginated lists get the standard envelope, API Resources render themselves.
 *
 * @internal Used by {@see \Glueful\Routing\Router}.
 */
final class ResponseNormalizer
{
    public function normalize(mixed $result, int $successStatus = 200): Response
    {
        // Pass through all Response types unchanged
        if ($result instanceof Response) {
            return $result;
        }

        if (is_string($result)) {
            return new Response($result);
        }

        // A returned response object may carry its own envelope message via
        // HasResponseMessage; otherwise the existing per-status defaults are used.
        $message = $result instanceof HasResponseMessage
            ? $result->responseMessage()
            : null;

        // A paginated list renders the flat Glueful pagination envelope. Always 200,
        // matching ApiResponse::paginated() (which has no status parameter) — a
        // #[ResponseStatus] on a PaginatedResponse-returning handler has no effect
        // (a paginated GET is 200 by nature). Use CollectionResponse for a non-200
        // collection success status.
        if ($result instanceof PaginatedResponse) {
            return ApiResponse::paginated(
                array_values($this->serializeResponseItems($result->items)),
                $result->total,
                $result->page,
                $result->perPage,
                null,
                $message ?? 'Data retrieved successfully',
            );
        }

        // A plain collection renders {success, message, data: [...]} at the success status.
        if ($result instanceof CollectionResponse) {
            $data = $this->serializeResponseItems($result->items);
            return match ($successStatus) {
                200 => ApiResponse::success($data, $message ?? 'Success'),
                201 => ApiResponse::created($data, $message ?? 'Created successfully'),
                default => new ApiResponse(
                    ['success' => true, 'message' => $message ?? 'Success', 'data' => $data],
                    $successStatus
                ),
            };
        }

        // Envelope a ResponseData DTO into the standard Glueful response with the
        // declared success status. Must precede the generic array/object fallback.
        if ($result instanceof ResponseData) {
            $data = (new ResponseDataSerializer())->toArray($result);
            return match ($successStatus) {
                200 => ApiResponse::success($data, $message ?? 'Success'),
                201 => ApiResponse::created($data, $message ?? 'Created successfully'),
                // Build the envelope with its final status in one place (preferred
                // over mutating success()).
                default => new ApiResponse(
                    ['success' => true, 'message' => $message ?? 'Success', 'data' => $data],
                    $successStatus
                ),
            };
        }

        // Auto-normalize a returned framework API Resource through its OWN toResponse().
        // The Resource owns its envelope/semantics — do NOT re-wrap it in the
        // ResponseData envelope. Must precede the generic object/array fallback (a
        // ResourceCollection is an iterable object that would otherwise be JSON-encoded
        // raw). Only the known framework Resource types are matched — never an arbitrary
        // object that merely has a toResponse() method. A Resource the controller already
        // turned into a Response is caught by the Response passthrough above. Unlike the
        // PaginatedResponse DTO branch above (always 200), a PaginatedResourceResponse
        // Resource DOES honor #[ResponseStatus] via its own toResponse($status) — the
        // asymmetry is intentional (the Resource owns its status semantics).
        if (
            $result instanceof JsonResource
            || $result instanceof ResourceCollection
            || $result instanceof PaginatedResourceResponse
        ) {
            return $result->toResponse($successStatus);
        }

        if (is_array($result) || is_object($result)) {
            return new JsonResponse($result);
        }

        return new Response((string) $result);
    }

    /**
     * Serialize a list of response items: each ResponseData DTO becomes an array
     * via the serializer; arrays and scalars pass through unchanged. A plain
     * (non-ResponseData) object also passes through as-is and is later encoded by
     * json_encode — so it does NOT get the serializer's enum/DateTime/cycle
     * handling. Wrap such values in a ResponseData DTO if you need that.
     *
     * @param  array<int, mixed> $items
     * @return array<int, mixed>
     */
    private function serializeResponseItems(array $items): array
    {
        $serializer = new ResponseDataSerializer();
        return array_map(
            static fn (mixed $item): mixed => $item instanceof ResponseData
                ? $serializer->toArray($item)
                : $item,
            $items,
        );
    }
}
