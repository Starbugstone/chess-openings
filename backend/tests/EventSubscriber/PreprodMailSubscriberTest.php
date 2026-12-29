<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\PreprodMailSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

final class PreprodMailSubscriberTest extends TestCase
{
    public function testProductionMailIsUntouched(): void
    {
        $sent = $this->send('production', 'tester@chess-club.fr');
        self::assertSame(['learner@chess-club.fr', 'hidden@chess-club.fr'], $this->recipients($sent));
        self::assertStringContainsString('Subject: Confirm', $sent->toString());
    }

    public function testPreprodMailReachesOnlyTheTestMailbox(): void
    {
        $sent = $this->send('preprod', 'tester@chess-club.fr');
        self::assertSame(['tester@chess-club.fr'], $this->recipients($sent));
        self::assertStringContainsString('Subject: [preprod] Confirm', $sent->toString());
    }

    public function testPreprodWithoutTestMailboxSendsNothing(): void
    {
        self::assertNull($this->send('preprod', ''));
    }

    private function send(string $stage, string $recipient): ?SentMessage
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PreprodMailSubscriber($stage, $recipient));
        $transport = new class($dispatcher) extends AbstractTransport {
            protected function doSend(SentMessage $message): void
            {
            }

            public function __toString(): string
            {
                return 'test://';
            }
        };

        return $transport->send((new Email())->from('site@chess-club.fr')->to('learner@chess-club.fr')->bcc('hidden@chess-club.fr')->subject('Confirm')->text('Link'));
    }

    /** @return list<string> */
    private function recipients(?SentMessage $sent): array
    {
        self::assertNotNull($sent);

        return array_map(static fn ($address): string => $address->getAddress(), $sent->getEnvelope()->getRecipients());
    }
}
