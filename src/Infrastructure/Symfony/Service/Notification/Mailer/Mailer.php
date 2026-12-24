<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Service\Notification\Mailer;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * @codeCoverageIgnore
 */
readonly class Mailer
{
    public function __construct(
        private Environment $twig,
        private MailerInterface $mailer,
        #[Autowire(param: 'mailer_reply')]
        private string $fromAddress,
        #[Autowire(param: 'app_title')]
        private string $fromName,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function sendEmail(string $to, string $subject, string $template, array $context, ?bool $response = null): void
    {
        try {
            $email = new TemplatedEmail()
                ->from(new Address($this->fromAddress, $this->fromName))
                ->to($to)
                ->subject($subject)
                ->htmlTemplate($template)
                ->context($context)
                ->html($this->twig->render($template, $context));

            $this->mailer->send($email);
        } catch (TransportExceptionInterface|LoaderError|RuntimeError|SyntaxError $e) {
            $this->logger?->error('send-email', ['email' => $to, 'ex' => $e]);

            throw new RuntimeException('Failed to send email. Please try again later.');
        }
    }
}
