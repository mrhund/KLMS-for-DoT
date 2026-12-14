<?php

namespace App\Tests\Functional\Site;

use App\Tests\Functional\DatabaseWebTestCase;

class LoginTest extends DatabaseWebTestCase
{
    public function testRegistrationShowsPrivacyLinkAndBirthdate(): void
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->request('GET', '/register');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('a[href="/content/privacy"]');
        $this->assertSelectorExists('input[name="user_register[birthdate]"]');
        $this->assertSelectorExists('#poll-widget-root');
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