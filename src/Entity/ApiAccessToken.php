<?php

namespace App\Entity;

use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable;
use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[Auditable]
#[ORM\Entity]
#[UniqueEntity(fields: ['accessTokenHash'])]
class ApiAccessToken {

    use IdTrait;
    use UuidTrait;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'cascade')]
    private User $user;

    /**
     * Only the hash is stored, so a copy of the database grants no access to the API. The token is random and long, so a
     * plain hash suffices.
     */
    #[ORM\Column(type: 'string', length: 64, unique: true)]
    #[Ignore]
    private string $accessTokenHash;

    /**
     * Known only while the token is created, so the portal shows it exactly once.
     */
    private string|null $accessToken = null;

    #[ORM\Column(type: 'string')]
    #[Assert\NotBlank()]
    private string $description = '';

    public function __construct() {
        $this->uuid = Uuid::uuid4()->toString();
    }

    public function getUser(): User {
        return $this->user;
    }

    public function setUser(User $user): ApiAccessToken {
        $this->user = $user;
        return $this;
    }

    public static function hash(#[SensitiveParameter] string $accessToken): string {
        return hash('sha256', $accessToken);
    }

    public function getAccessToken(): ?string {
        return $this->accessToken;
    }

    public function setAccessToken(#[SensitiveParameter] string $accessToken): ApiAccessToken {
        $this->accessToken = $accessToken;
        $this->accessTokenHash = self::hash($accessToken);
        return $this;
    }

    public function getDescription(): string {
        return $this->description;
    }

    public function setDescription(string $description): ApiAccessToken {
        $this->description = $description;
        return $this;
    }
}
