<?php

namespace App\Tests\Unit\Service;

use App\Entity\Email;
use App\Entity\User;
use App\Helper\EmailRecipient;
use App\Service\EmailService;
use App\Service\SettingService;
use App\Service\TicketService;
use App\Service\WalletWalletService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Twig\Environment;

class EmailServiceTest extends TestCase
{
    private function createService(MailerInterface $mailer, UrlGeneratorInterface $router): EmailService
    {
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturn('<a href="https://example.test/unsubscribe?token=UNSUBSCRIBE_URL_TOKEN_PLACEHOLDER">Unsubscribe</a>');
        return new EmailService(
            $mailer,
            $this->createMock(LoggerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(SettingService::class),
            $twig,
            $this->createMock(MessageBusInterface::class),
            $this->createMock(TicketService::class),
            $this->createMock(WalletWalletService::class),
            $router,
            'test-secret',
        );
    }

    private function createRouter(string $scheme): UrlGeneratorInterface
    {
        $routes = new RouteCollection();
        $routes->add('email_unsubscribe', new Route('/unsubscribe'));

        return new UrlGenerator($routes, new RequestContext('', 'GET', 'example.test', $scheme));
    }

    public function testUnsubscribeHeadersArePersonalizedAndExcludedFromHookEmails(): void
    {
        $messages = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function ($message) use (&$messages): void {
            $messages[] = $message;
        });
        $service = $this->createService($mailer, $this->createRouter('https'));
        $template = (new Email())->setSubject('Test')->setBody('Body')->setDesignFile(EmailService::DESIGN_STANDARD);
        $firstId = Uuid::fromInteger('1');
        $secondId = Uuid::fromInteger('2');
        $first = EmailRecipient::fromUser((new User())->setUuid($firstId)->setEmail('first@example.test'));
        $second = EmailRecipient::fromUser((new User())->setUuid($secondId)->setEmail('second@example.test'));

        $service->sendByTemplate($template, $first);
        $service->sendByTemplate($template, $second);
        $service->sendByApplicationHook(EmailService::APP_HOOK_CHANGE_NOTIFICATION, $first, ['message' => 'Test']);

        self::assertCount(3, $messages);
        $urls = [];
        foreach (array_slice($messages, 0, 2) as $index => $message) {
            self::assertInstanceOf(MimeEmail::class, $message);
            $header = $message->getHeaders()->get('List-Unsubscribe');
            self::assertNotNull($header);
            self::assertMatchesRegularExpression('/^<https:\/\/example\.test\/unsubscribe\?token=([a-f0-9]{96})&one_click=1>$/', $header->getBodyAsString());
            self::assertStringContainsString('List-Unsubscribe: '.$header->getBodyAsString(), $message->toString());
            $urls[] = $header->getBodyAsString();
            parse_str((string) parse_url(trim($header->getBodyAsString(), '<>'), PHP_URL_QUERY), $query);
            self::assertTrue($service->handleUnsubscribeToken($query['token'])->equals([$firstId, $secondId][$index]));
            self::assertStringContainsString($query['token'], $message->getHtmlBody());
            self::assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
        }
        self::assertNotSame($urls[0], $urls[1]);
        self::assertNull($messages[2]->getHeaders()->get('List-Unsubscribe'));
        self::assertNull($messages[2]->getHeaders()->get('List-Unsubscribe-Post'));
    }

    public function testInsecureUnsubscribeUrlPreventsSending(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $service = $this->createService($mailer, $this->createRouter('http'));
        $template = (new Email())->setSubject('Test')->setBody('Body')->setDesignFile(EmailService::DESIGN_STANDARD);
        $recipient = EmailRecipient::fromUser((new User())->setUuid(Uuid::fromInteger('1'))->setEmail('first@example.test'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The one-click unsubscribe URL must use HTTPS.');
        $service->sendByTemplate($template, $recipient);
    }
}
