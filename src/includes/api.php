<?php
declare(strict_types=1);

/*
 * Shared start and finish for JSON API endpoints, so each endpoint only reads its input and
 * calls a service:
 *
 *   $user = api_post_endpoint(['customer']);
 *   $data = read_json();
 *   api_respond(fn () => (new OrderService(db()))->cancel(...), 'Unable to cancel this order.');
 */

/**
 * For an endpoint that changes data: the caller must be signed in with one of $roles (401/403),
 * use POST (405) and send the session's form token (419). Returns the signed-in user.
 *
 * @param list<string> $roles
 * @return array<string, mixed>
 */
function api_post_endpoint(array $roles): array
{
    $user = require_api_role($roles);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        json_response(['error' => 'Method not allowed'], 405);
    }
    verify_csrf();
    return $user;
}

/**
 * Runs the endpoint's work and sends what it returns as JSON with $status. Failures become:
 *   InvalidFieldException                      422 {"error", "field"}
 *   NotFoundException                          404
 *   PaymentGatewayException                    502
 *   other InvalidArgumentException/DomainException  422
 *   database unreachable                       503 with $failure (logged)
 *   anything else                              500 with $failure (logged)
 * Services roll back their own transactions before throwing.
 *
 * @param callable(): array<string, mixed> $work
 */
function api_respond(callable $work, string $failure, int $status = 200): never
{
    try {
        $result = $work();
    } catch (InvalidFieldException $e) {
        json_response(['error' => $e->getMessage(), 'field' => $e->field], 422);
    } catch (NotFoundException $e) {
        json_response(['error' => $e->getMessage()], 404);
    } catch (PaymentGatewayException $e) {
        json_response(['error' => $e->getMessage()], 502);
    } catch (InvalidArgumentException | DomainException $e) {
        json_response(['error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        report_error($e);
        json_response(['error' => $failure], is_database_unavailable($e) ? 503 : 500);
    }
    json_response($result, $status);
}
