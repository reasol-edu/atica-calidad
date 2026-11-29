<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TeacherRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

use function Symfony\Component\Clock\now;

#[ORM\Entity(repositoryClass: TeacherRepository::class)]
class Teacher implements UserInterface, PasswordAuthenticatedUserInterface, \Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface, \Scheb\TwoFactorBundle\Model\BackupCodeInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Embedded(class: PersonName::class)]
    private PersonName $name;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 180)]
    private string $username;

    #[ORM\Column]
    private bool $admin = false;

    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    #[ORM\Column]
    private bool $external = false;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column]
    private bool $forcePasswordChange = false;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    private ?string $email = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $pendingEmail = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $emailVerificationToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emailVerificationTokenExpiresAt = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $passwordResetToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordResetTokenExpiresAt = null;

    /**
     * Two-step verification (optional, setting «security.two_factor»): the TOTP secret of the authenticator app (base32), set when
     * the teacher confirms it with a first code (TwoFactorEnrolment), null when not enrolled.
     */
    #[ORM\Column(length: 128, nullable: true)]
    private ?string $totpSecret = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $totpEnabledAt = null;

    /**
     * The single-use recovery codes, as SHA-256 of each (they are only shown once, when generated): one is crossed out when used.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $backupCodes = null;

    /** @var Collection<int, AcademicYear> */
    #[ORM\ManyToMany(targetEntity: AcademicYear::class, mappedBy: 'teachers', fetch: 'EXTRA_LAZY')]
    private Collection $academicYears;

    public function __construct(PersonName $name)
    {
        $this->name   = $name;
        $this->academicYears = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): PersonName
    {
        return $this->name;
    }

    public function setName(PersonName $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    public function getUserIdentifier(): string
    {
        if ($this->username === '') {
            throw new \LogicException('Username cannot be empty');
        }

        return $this->username;
    }

    public function getRoles(): array
    {
        $roles = ['ROLE_TEACHER'];
        if ($this->admin) {
            $roles[] = 'ROLE_ADMIN';
        }

        return $roles;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public function setAdmin(bool $admin): static
    {
        $this->admin = $admin;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function eraseCredentials(): void {}

    // ── Two-step verification ─────────────────────────────────────────────────

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpSecret !== null && $this->totpEnabledAt !== null;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): ?\Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface
    {
        return $this->totpSecret === null ? null : new \Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration($this->totpSecret, \Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function getTotpEnabledAt(): ?\DateTimeImmutable
    {
        return $this->totpEnabledAt;
    }

    /**
     * Turns two-step verification on with a secret already confirmed by a code, and the hashes of a fresh set of recovery codes.
     *
     * @param list<string> $backupCodeHashes
     */
    public function enableTotp(string $secret, array $backupCodeHashes, \DateTimeImmutable $at): static
    {
        $this->totpSecret    = $secret;
        $this->totpEnabledAt = $at;
        $this->backupCodes   = $backupCodeHashes;

        return $this;
    }

    /** Off: the teacher turned it off, or an administrator reset it (a lost phone). */
    public function disableTotp(): static
    {
        $this->totpSecret    = null;
        $this->totpEnabledAt = null;
        $this->backupCodes   = null;

        return $this;
    }

    /** @param list<string> $backupCodeHashes */
    public function replaceBackupCodes(array $backupCodeHashes): static
    {
        $this->backupCodes = $backupCodeHashes;

        return $this;
    }

    public function countBackupCodes(): int
    {
        return count($this->backupCodes ?? []);
    }

    public function isBackupCode(string $code): bool
    {
        return in_array(self::backupCodeHash($code), $this->backupCodes ?? [], true);
    }

    public function invalidateBackupCode(string $code): void
    {
        $this->backupCodes = array_values(array_filter($this->backupCodes ?? [], static fn (string $hash): bool => $hash !== self::backupCodeHash($code)));
    }

    /** How a recovery code is kept: its SHA-256, typed with or without the hyphen and in any case. */
    public static function backupCodeHash(string $code): string
    {
        return hash('sha256', strtoupper(str_replace(['-', ' '], '', $code)));
    }

    public function isExternal(): bool
    {
        return $this->external;
    }

    public function setExternal(bool $external): static
    {
        $this->external = $external;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function isForcePasswordChange(): bool
    {
        return $this->forcePasswordChange;
    }

    public function setForcePasswordChange(bool $forcePasswordChange): static
    {
        $this->forcePasswordChange = $forcePasswordChange;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    public function setPendingEmail(?string $pendingEmail): static
    {
        $this->pendingEmail = $pendingEmail;

        return $this;
    }

    /**
     * Deterministic hash (not for passwords) so we can look up by equality
     * in the DB the record whose plain token arrives via URL, without ever
     * storing the usable token in plain text.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getEmailVerificationToken(): ?string
    {
        return $this->emailVerificationToken;
    }

    public function setEmailVerificationToken(?string $token): static
    {
        $this->emailVerificationToken = $token !== null ? self::hashToken($token) : null;

        return $this;
    }

    public function getEmailVerificationTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->emailVerificationTokenExpiresAt;
    }

    public function setEmailVerificationTokenExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->emailVerificationTokenExpiresAt = $expiresAt;

        return $this;
    }

    public function isEmailVerificationTokenExpired(): bool
    {
        return $this->emailVerificationTokenExpiresAt === null
            || $this->emailVerificationTokenExpiresAt < now();
    }

    public function getPasswordResetToken(): ?string
    {
        return $this->passwordResetToken;
    }

    public function setPasswordResetToken(?string $token): static
    {
        $this->passwordResetToken = $token !== null ? self::hashToken($token) : null;

        return $this;
    }

    public function getPasswordResetTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->passwordResetTokenExpiresAt;
    }

    public function setPasswordResetTokenExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->passwordResetTokenExpiresAt = $expiresAt;

        return $this;
    }

    public function isPasswordResetTokenExpired(): bool
    {
        return $this->passwordResetTokenExpiresAt === null
            || $this->passwordResetTokenExpiresAt < now();
    }

    /** @return Collection<int, AcademicYear> */
    public function getAcademicYears(): Collection
    {
        return $this->academicYears;
    }

    public function addAcademicYear(AcademicYear $year): static
    {
        if (!$this->academicYears->contains($year)) {
            $this->academicYears->add($year);
            $year->addTeacher($this);
        }

        return $this;
    }

    public function removeAcademicYear(AcademicYear $year): static
    {
        if ($this->academicYears->removeElement($year)) {
            $year->removeTeacher($this);
        }

        return $this;
    }
}
