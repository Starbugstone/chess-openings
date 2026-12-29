<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** On preprod, every message goes to one test mailbox, or nowhere when none is configured. */
final readonly class PreprodMailSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%env(SITE_STAGE)%')] private string $stage,
        #[Autowire('%env(PREPROD_MAIL_RECIPIENT)%')] private string $recipient,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After Symfony's own envelope listener (-255), so nothing can restore the real recipients.
        return [MessageEvent::class => ['redirect', -512]];
    }

    public function redirect(MessageEvent $event): void
    {
        if ('preprod' !== $this->stage) {
            return;
        }
        if ('' === $this->recipient) {
            $event->reject();

            return;
        }
        $event->getEnvelope()->setRecipients([new Address($this->recipient)]);
        $message = $event->getMessage();
        if ($message instanceof Email) {
            $message->subject('[preprod] '.$message->getSubject());
        }
    }
}
