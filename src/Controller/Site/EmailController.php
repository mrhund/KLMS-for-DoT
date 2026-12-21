<?php

namespace App\Controller\Site;

use App\Entity\User;
use App\Idm\IdmManager;
use App\Idm\IdmRepository;
use App\Service\EmailService;
use App\Service\TokenService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class EmailController extends AbstractController
{
    private readonly EmailService $mailService;
    private readonly TokenService $tokenService;
    private readonly IdmManager $manager;
    private readonly IdmRepository $userRepo;

    public function __construct(EmailService $mailService, TokenService $tokenService, IdmManager $manager)
    {
        $this->mailService = $mailService;
        $this->tokenService = $tokenService;
        $this->manager = $manager;
        $this->userRepo = $manager->getRepository(User::class);
    }

    #[Route(path: '/unsubscribe', name: 'email_unsubscribe')]
    public function unsubscribe(Request $request): Response
    {
        $oneClick = $request->isMethod('POST');
        if ($oneClick && $request->request->get('List-Unsubscribe') !== 'One-Click') {
            return new Response('Invalid one-click request.', Response::HTTP_BAD_REQUEST);
        }

        $token = strval($request->get('token', ''));
        if (empty($token)) {
            if ($oneClick) {
                return new Response('Missing token.', Response::HTTP_BAD_REQUEST);
            }
            return $this->redirectToRoute('news');
        }
        $uuid = $this->mailService->handleUnsubscribeToken($token);
        if (empty($uuid)) {
            if ($oneClick) {
                return new Response('Invalid token.', Response::HTTP_BAD_REQUEST);
            }
            $this->addFlash('error', 'Ungültigen Token übermittelt.');

            return $this->redirectToRoute('news');
        }
        if (!$oneClick && $request->query->get('one_click') === '1') {
            return $this->render('site/email/unsubscribe.html.twig', ['token' => $token]);
        }
        $user = $this->userRepo->findOneById($uuid);
        if (empty($user)) {
            if ($oneClick) {
                return new Response('User not found.', Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', 'User nicht gefunden.');

            return $this->redirectToRoute('news');
        }
        $user->setInfoMails(false);
        $this->manager->flush();
        if ($oneClick) {
            return new Response('Newsletter abbestellt.', Response::HTTP_OK);
        }
        $this->addFlash('success', "Newsletter für {$user->getEmail()} wurde abbestellt.");

        return $this->redirectToRoute('app_login');
    }
}
