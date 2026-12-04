<?php

namespace Glueful\Queue\Jobs;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Notifications\Exceptions\NotificationContextRequiredException;
use Glueful\Queue\Job;
use Glueful\Http\Exceptions\Domain\BusinessLogicException;
use Glueful\Logging\FrameworkLogger;

/**
 * Send Notification Job
 *
 * Handles asynchronous sending of notifications through various channels.
 * Supports multiple notification types and provides robust retry logic
 * for better delivery reliability.
 *
 * Features:
 * - Multiple notification channels (email, SMS, push, etc.)
 * - Enhanced retry logic for better delivery
 * - Notification status tracking
 * - Fallback mechanisms for failed deliveries
 *
 * Usage:
 * ```php
 * $job = new SendNotification([
 *     'type' => 'email',
 *     'recipient' => 'user@example.com',
 *     'subject' => 'Welcome!',
 *     'message' => 'Welcome to our platform',
 *     'template' => 'welcome_email'
 * ]);
 * Queue::push($job);
 * ```
 *
 * @package Glueful\Queue\Jobs
 */
class SendNotification extends Job
{
    protected ?ApplicationContext $context;

    /** @var array<int, string> Supported notification types */
    private const SUPPORTED_TYPES = [
        'email',
        'sms',
        'whatsapp',
        'push',
        'webhook',
        'slack',
        'discord'
    ];

    /**
     * Send the notification
     *
     * @return void
     * @throws \Exception If notification sending fails
     */
    public function __construct(array $data = [], ?ApplicationContext $context = null)
    {
        parent::__construct($data);
        $this->context = $context;
    }

    public function handle(): void
    {
        $data = $this->getData();

        // Validate notification data
        $this->validateNotificationData($data);

        // Get notification service
        $notificationService = $this->getNotificationService();

        // Create a temporary notifiable for this notification
        $notifiable = new class ($data['recipient'], $data['type'] ?? 'email') implements
            \Glueful\Notifications\Contracts\Notifiable
        {
            private string $recipient;
            private string $type;

            public function __construct(string $recipient, string $type)
            {
                $this->recipient = $recipient;
                $this->type = $type;
            }

            public function routeNotificationFor(string $channel): string
            {
                return $this->recipient;
            }

            public function getNotifiableId(): string
            {
                return md5($this->recipient);
            }

            public function getNotifiableType(): string
            {
                return 'notification_recipient';
            }

            public function shouldReceiveNotification(string $notificationType, string $channel): bool
            {
                return true;
            }

            public function getNotificationPreferences(): array
            {
                return [$this->type => true];
            }
        };

        // Send notification using NotificationService
        $result = $notificationService->send(
            $data['notification_type'] ?? 'general',
            $notifiable,
            $data['subject'] ?? 'Notification',
            $data,
            [
                'channels' => [$data['type'] ?? 'email'],
                'template_name' => $data['template'] ?? null
            ]
        );

        // Parse the result for the actual channel/type (not email-specific).
        $parsedResult = \Glueful\Notifications\Utils\NotificationResultParser::parse(
            $result,
            ['recipient' => $data['recipient']],
            'Notification sent successfully',
            'Failed to send notification',
            (string)($data['type'] ?? 'email')
        );

        // Log successful notification
        $this->logNotificationResult($data['type'], $data, $parsedResult, $parsedResult['success']);

        if ((bool)$parsedResult['success'] === false) {
            throw BusinessLogicException::operationNotAllowed(
                'notification_sending',
                $parsedResult['message'] ?? 'Failed to send notification'
            );
        }
    }

    /**
     * Handle notification failure
     *
     * @param \Exception $exception Exception that caused failure
     * @return void
     */
    #[\Override]
    public function failed(\Exception $exception): void
    {
        $data = $this->getData();

        FrameworkLogger::for($this->context)->error('Failed to send notification', [
            'type' => $data['type'] ?? 'unknown',
            'recipient' => $data['recipient'] ?? 'unknown',
            'error' => $exception->getMessage(),
        ]);

        // Log failed notification
        $this->logNotificationResult(
            $data['type'] ?? 'unknown',
            $data,
            ['error' => $exception->getMessage()],
            false
        );

        // Try fallback notification if configured
        $this->tryFallbackNotification($data, $exception);
    }

    /**
     * Get maximum retry attempts for notifications
     *
     * Notifications get more retries due to external service dependencies
     *
     * @return int Max attempts
     */
    #[\Override]
    public function getMaxAttempts(): int
    {
        // Check if specific max attempts is set in job data
        $data = $this->getData();
        if (isset($data['max_attempts'])) {
            return (int) $data['max_attempts'];
        }

        // Default to 5 retries for notifications
        return 5;
    }

    /**
     * Get timeout for notification processing
     *
     * @return int Timeout in seconds
     */
    #[\Override]
    public function getTimeout(): int
    {
        $data = $this->getData();

        // Allow longer timeout for certain notification types
        $type = $data['type'] ?? 'email';

        return match ($type) {
            'webhook' => 120, // Webhooks might be slower
            'email' => 90,    // Email sending can take time
            'sms' => 45,      // SMS is usually faster
            'whatsapp' => 45, // WhatsApp (provider API) similar to SMS
            'push' => 30,     // Push notifications are quick
            default => 60     // Default timeout
        };
    }

    /**
     * Validate notification data
     *
     * @param array<string, mixed> $data Notification data
     * @return void
     * @throws \InvalidArgumentException If validation fails
     */
    private function validateNotificationData(array $data): void
    {
        // Check required fields
        if (!isset($data['type'])) {
            throw new \InvalidArgumentException('Notification type is required');
        }

        if (!isset($data['recipient'])) {
            throw new \InvalidArgumentException('Notification recipient is required');
        }

        // Validate notification type
        if (!in_array($data['type'], self::SUPPORTED_TYPES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported notification type '{$data['type']}'. Supported types: " .
                implode(', ', self::SUPPORTED_TYPES)
            );
        }

        // Type-specific validation
        switch ($data['type']) {
            case 'email':
                if (filter_var($data['recipient'], FILTER_VALIDATE_EMAIL) === false) {
                    throw new \InvalidArgumentException('Invalid email address');
                }
                if (
                    !isset($data['subject']) || $data['subject'] === '' ||
                    !isset($data['message']) || $data['message'] === ''
                ) {
                    throw new \InvalidArgumentException('Email subject and message are required');
                }
                break;

            case 'sms':
                if (!$this->isValidPhoneNumber($data['recipient'])) {
                    throw new \InvalidArgumentException('Invalid phone number');
                }
                if (!isset($data['message']) || $data['message'] === '') {
                    throw new \InvalidArgumentException('SMS message is required');
                }
                break;

            case 'webhook':
                if (filter_var($data['recipient'], FILTER_VALIDATE_URL) === false) {
                    throw new \InvalidArgumentException('Invalid webhook URL');
                }
                break;
        }
    }

    /**
     * Get notification service instance
     *
     * @return \Glueful\Notifications\Services\NotificationService Notification service
     * @throws \Exception If service not available
     */
    private function getNotificationService(): \Glueful\Notifications\Services\NotificationService
    {
        // Notification dispatch resolves through the container's shared service (whose dispatcher
        // carries core + extension-registered channels/hooks). No ad-hoc managers or hardcoded
        // extension wiring — extensions self-register via their ServiceProvider::boot().
        if ($this->context === null) {
            throw NotificationContextRequiredException::forConsumer(self::class);
        }

        $container = container($this->context);
        $service = $container->has(\Glueful\Notifications\Services\NotificationService::class)
            ? $container->get(\Glueful\Notifications\Services\NotificationService::class)
            : null;
        if (!$service instanceof \Glueful\Notifications\Services\NotificationService) {
            throw NotificationContextRequiredException::forConsumer(self::class);
        }

        return $service;
    }

    /**
     * Log notification result
     *
     * @param string $type Notification type
     * @param array<string, mixed> $data Notification data
     * @param array<string, mixed> $result Send result
     * @param bool $success Whether notification was successful
     * @return void
     */
    private function logNotificationResult(string $type, array $data, array $result, bool $success): void
    {
        $logData = [
            'job_uuid' => $this->getUuid(),
            'type' => $type,
            'recipient' => $data['recipient'],
            'success' => $success,
            'attempts' => $this->getAttempts(),
            'result' => $result,
            'timestamp' => time()
        ];

        // Log to appropriate destination
        if ($success) {
            FrameworkLogger::for($this->context)->info('Notification sent successfully', $logData);
        } else {
            FrameworkLogger::for($this->context)->warning('Notification failed', $logData);
        }
    }

    /**
     * Try fallback notification method
     *
     * @param array<string, mixed> $data Original notification data
     * @param \Exception $exception Original exception
     * @return void
     */
    private function tryFallbackNotification(array $data, \Exception $exception): void
    {
        // Only try fallback if configured
        if (!isset($data['fallback'])) {
            return;
        }

        // Fallback delivery is not implemented. This used to log "Fallback notification queued"
        // while nothing was queued; say what actually happened instead.
        FrameworkLogger::for($this->context)->warning(
            'Fallback notification not sent: fallback delivery is not implemented',
            [
                'fallback_keys' => is_array($data['fallback']) ? array_keys($data['fallback']) : [],
                'original_error' => $exception->getMessage(),
            ]
        );
    }

    /**
     * Validate phone number format
     *
     * @param string $phone Phone number
     * @return bool True if valid
     */
    private function isValidPhoneNumber(string $phone): bool
    {
        // Simple phone validation - could be enhanced
        return preg_match('/^\+?[1-9]\d{1,14}$/', $phone) === 1;
    }

    /**
     * Create notification job with validation
     *
     * @param string $type Notification type
     * @param string $recipient Recipient (email, phone, URL, etc.)
     * @param string $message Message content
     * @param array<string, mixed> $options Additional options
     * @return self SendNotification job
     * @throws \InvalidArgumentException If invalid parameters
     */
    public static function create(
        string $type,
        string $recipient,
        string $message,
        array $options = []
    ): self {
        $data = array_merge($options, [
            'type' => $type,
            'recipient' => $recipient,
            'message' => $message
        ]);

        $job = new self($data);

        // Validate the created job
        $job->validateNotificationData($data);

        return $job;
    }

    /**
     * Create email notification job
     *
     * @param string $recipient Email address
     * @param string $subject Email subject
     * @param string $message Email content
     * @param array<string, mixed> $options Additional options
     * @return self SendNotification job
     */
    public static function email(
        string $recipient,
        string $subject,
        string $message,
        array $options = []
    ): self {
        return self::create('email', $recipient, $message, array_merge($options, [
            'subject' => $subject
        ]));
    }

    /**
     * Create SMS notification job
     *
     * @param string $recipient Phone number
     * @param string $message SMS content
     * @param array<string, mixed> $options Additional options
     * @return self SendNotification job
     */
    public static function sms(
        string $recipient,
        string $message,
        array $options = []
    ): self {
        return self::create('sms', $recipient, $message, $options);
    }

    /**
     * Get job description for logging
     *
     * @return string Job description
     */
    #[\Override]
    public function getDescription(): string
    {
        $data = $this->getData();
        return sprintf(
            'SendNotification: %s to %s (UUID: %s)',
            $data['type'] ?? 'unknown',
            $data['recipient'] ?? 'unknown',
            $this->getUuid()
        );
    }

    /**
     * Get notification summary for monitoring
     *
     * @return array<string, mixed> Notification summary
     */
    public function getNotificationSummary(): array
    {
        $data = $this->getData();

        return [
            'type' => $data['type'] ?? null,
            'recipient' => $data['recipient'] ?? null,
            'has_subject' => isset($data['subject']),
            'message_length' => strlen($data['message'] ?? ''),
            'has_template' => isset($data['template']),
            'has_fallback' => isset($data['fallback'])
        ];
    }
}
