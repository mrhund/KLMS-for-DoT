<?php

namespace App\Tests\Functional\Site;

use App\Controller\Site\AccountController;
use App\Service\SettingService;
use App\Service\TokenService;
use App\Tests\Functional\DatabaseWebTestCase;
use Ramsey\Uuid\Uuid;

class LoginTest extends DatabaseWebTestCase
{
    public function testRegistrationIsEnabledByDefault(): void
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[name="user_register"]');

        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('a[href="/register"]');
    }

    public function testDisabledRegistrationRejectsGetAndPost(): void
    {
        $this->databaseTool->loadFixtures([]);
        self::getContainer()->get(SettingService::class)->set('site.registration.enabled', '0');

        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, '/register');
            $this->assertResponseStatusCodeSame(404);
            $this->assertSelectorNotExists('form[name="user_register"]');
        }
        $this->assertSame(0, $this->mock->countRequests());
    }

    public function testDisabledRegistrationHidesLinksAndKeepsLoginAndPasswordReset(): void
    {
        $this->databaseTool->loadFixtures([]);
        self::getContainer()->get(SettingService::class)->set('site.registration.enabled', '0');
        $user = Uuid::fromInteger(2);
        $token = self::getContainer()->get(TokenService::class)
            ->generateToken($user, AccountController::TOKEN_PW_RESET_STRING);

        foreach (['/', '/login', '/reset', '/reset_pw?'.http_build_query(['user' => $user->toString(), 'token' => $token])] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorNotExists('a[href="/register"]');
        }

        $this->assertSelectorExists('input[type="password"]');
        $this->login('user2@localhost.local');
    }

    public function testLoginHelperUsesBrowserSession(): void
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->followRedirects(false);

        $this->login('user2@localhost.local');
        $this->assertSelectorTextContains('#dropdownMenuUser', 'User 2');
        $this->logout();
    }

    public function testLoginAndLogout()
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->followRedirects();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('user2@localhost.local');
        $form['password']->setValue('user2');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "User 2");
        $this->assertSelectorNotExists('.alert-error');

        $this->client->request('GET', '/logout');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
    }

    public function testLoginUserNotFound()
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->followRedirects(false);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('unkown@localhost.local');
        $form['password']->setValue('pa$$word');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
        $this->assertSelectorExists('.alert-error');
    }

    public function testLoginNotConfirmedUser()
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->followRedirects(false);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('user16@localhost.local');
        $form['password']->setValue('pa$$word');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
        $this->assertSelectorExists('.alert-error');
    }
}