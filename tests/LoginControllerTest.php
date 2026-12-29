<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class LoginControllerTest extends WebTestCase
{
    public function testLogin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $login = 'login-test-'.bin2hex(random_bytes(8));
        $user = (new User())->setLogin($login)->setFirstname('Test')->setLastname('User');
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password'));

        $connection->beginTransaction();
        try {
            $em->persist($user);
            $em->flush();

            $client->request('GET', '/login');
            self::assertResponseIsSuccessful();
            foreach ([[$login.'-missing', 'password'], [$login, 'bad-password']] as [$username, $password]) {
                $client->submitForm('Войти', ['_username' => $username, '_password' => $password]);
                self::assertResponseRedirects('/login');
                $client->followRedirect();
                self::assertResponseIsSuccessful();
                self::assertSelectorTextSame('.alert-danger', 'Неправильные логин или пароль');
                self::assertNull($container->get('security.token_storage')->getToken()?->getUser());
            }

            $client->submitForm('Войти', ['_username' => $login, '_password' => 'password']);
            self::assertResponseRedirects('/');
            $client->followRedirect();
            self::assertResponseRedirects('/login');
            $client->followRedirect();
            self::assertResponseRedirects('/dashboard');
            $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSame($login, $container->get('security.token_storage')->getToken()->getUserIdentifier());
            self::assertSelectorNotExists('.alert-danger');
        } finally {
            $connection->rollBack();
        }
    }
}
