<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Controller;

use Skymoonsun\TranslationBundle\MessageTranslator;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Translation helpers for an application's base controller.
 *
 * The translator arrives through a #[Required] setter, so controllers that
 * define their own constructor need no change. A translation problem never
 * breaks a response: the input is returned as it was.
 */
trait TranslatesMessages
{
    private ?MessageTranslator $messageTranslator = null;

    #[Required]
    public function setMessageTranslator(MessageTranslator $translator): void
    {
        $this->messageTranslator = $translator;
    }

    /**
     * Translates $message when it is a message key; any other text is returned untouched.
     *
     * @param array<string, mixed> $parameters placeholder => value, e.g. ['{max}' => 50]
     */
    protected function translate(string $message, array $parameters = []): string
    {
        try {
            return $this->messageTranslator?->transIfKey($message, $parameters) ?? $message;
        } catch (\Throwable) {
            return $message;
        }
    }

    /**
     * Translates every string value that is a message key; keys of the array are kept.
     *
     * @param array<array-key, mixed> $messages
     *
     * @return array<array-key, mixed>
     */
    protected function translateAll(array $messages): array
    {
        try {
            return $this->messageTranslator?->transAll($messages) ?? $messages;
        } catch (\Throwable) {
            return $messages;
        }
    }
}
