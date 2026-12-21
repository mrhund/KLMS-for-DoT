<?php

namespace App\Tests\Functional\Site;

use App\Tests\Functional\DatabaseWebTestCase;

class EmailControllerTest extends DatabaseWebTestCase
{
    private function unsubscribeUrl(): string
    {
        $uuid = '00000000000000000000000000000000';
        $token = $uuid.hash_hmac('sha256', 'un'.$uuid.'subscribe', $_ENV['APP_SECRET']);

        return '/unsubscribe?token='.$token;
    }

    public function testOneClickUnsubscribesAndCanBeRepeated(): void
    {
        $this->client->followRedirects(false);

        for ($i = 0; $i < 2; ++$i) {
            $this->client->request('POST', $this->unsubscribeUrl().'&one_click=1', ['List-Unsubscribe' => 'One-Click']);
            self::assertResponseStatusCodeSame(200);
            self::assertSame('Newsletter abbestellt.', $this->client->getResponse()->getContent());
        }

        self::assertGreaterThanOrEqual(1, $this->mock->countRequests('PATCH'));
        self::assertFalse($this->mock->getLastRequest()->body['infoMails']);
    }

    public function testOneClickRejectsInvalidRequestsWithoutUnsubscribing(): void
    {
        $this->client->request('POST', $this->unsubscribeUrl(), []);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/unsubscribe?token=invalid', ['List-Unsubscribe' => 'One-Click']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->mock->countRequests('PATCH'));
    }

    public function testExistingGetLinkStillUnsubscribesAndRedirects(): void
    {
        $this->client->followRedirects(false);
        $this->client->request('GET', $this->unsubscribeUrl());

        self::assertResponseRedirects('/login');
        self::assertFalse($this->mock->getLastRequest()->body['infoMails']);
    }

    public function testHeaderLinkRequiresConfirmationOnGet(): void
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->request('HEAD', $this->unsubscribeUrl().'&one_click=1');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->mock->countRequests('PATCH'));

        $crawler = $this->client->request('GET', $this->unsubscribeUrl().'&one_click=1');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->mock->countRequests('PATCH'));

        $this->client->submit($crawler->selectButton('Newsletter abbestellen')->form());
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->mock->getLastRequest()->body['infoMails']);
    }
}
