<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Validation;

use Glueful\Http\Exceptions\Handler;
use Glueful\Validation\FormRequest;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A FormRequest's messages() never reached the client: the exception handler rendered the raw
 * errors. They were also matched to rules by searching the default message text, so
 * "email.email" could replace a "field is required" error.
 */
final class FormRequestCustomMessagesTest extends TestCase
{
    public function testMessagesApplyByFieldAndRule(): void
    {
        $errors = $this->errorsFor(['title' => str_repeat('x', 20)]);

        self::assertSame(['Give it an email.'], $errors['email']);
        self::assertSame(['Keep the title short.'], $errors['title']);
    }

    public function testAFieldMessageCoversRulesWithoutTheirOwn(): void
    {
        $errors = $this->errorsFor(['email' => 'not-an-email', 'title' => 'ok']);

        self::assertSame(['That is not an email address.'], $errors['email']);
    }

    public function testTheHandlerRendersTheCustomMessages(): void
    {
        $exception = new ValidationException(['email' => ['The email field is required.']], [
            'email' => 'Give it an email.',
        ]);

        $response = (new Handler())->handle($exception, Request::create('/'));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['Give it an email.'], $payload['errors']['email'] ?? null);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, array<string>>
     */
    private function errorsFor(array $input): array
    {
        $request = new class (Request::create('/', 'POST', $input)) extends FormRequest {
            /** @return array<string, string> */
            public function rules(): array
            {
                return ['email' => 'required|email', 'title' => 'required|max:10'];
            }

            /** @return array<string, string> */
            public function messages(): array
            {
                // "email.email" first: matching on message text would pick it for "required" too.
                return [
                    'email.email' => 'That is not an email address.',
                    'email.required' => 'Give it an email.',
                    'title.max' => 'Keep the title short.',
                ];
            }
        };

        try {
            $request->validate();
        } catch (ValidationException $e) {
            return $e->toArray()['errors'];
        }

        self::fail('validation should have failed');
    }
}
