<?php

declare(strict_types=1);

namespace App\Presentation\SendMail\Dto;

use Symfony\Component\Validator\Constraints as Assert;

class SendMailInput
{
    #[Assert\NotBlank]
    #[Assert\Length(min: 2, max: 50)]
    public string $name;

    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 100)]
    public string $email;

    #[Assert\NotBlank]
    #[Assert\Length(min: 5, max: 100)]
    public string $subject;

    #[Assert\NotBlank]
    #[Assert\Length(min: 10, max: 1000)]
    public string $message;
}
