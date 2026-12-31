<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(name="app_note")
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_note')]
class Note
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    /**
     * @ORM\Column(type="string", length=255)
     */
    #[ORM\Column(type: 'string', length: 255)]
    public string $title = '';

    /**
     * @ORM\Column(type="integer")
     */
    #[ORM\Column(type: 'integer')]
    public int $missing = 0;
}
