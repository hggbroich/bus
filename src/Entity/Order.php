<?php

namespace App\Entity;

use App\Audit\AuditSecurityProvider;
use App\Doctrine\Encryption\Attribute\Encrypt;
use App\Doctrine\Encryption\Preview\IbanPreviewGenerator;
use App\Utils\DistanceUtils;
use DateTime;
use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable;
use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore as AuditIgnore;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Misd\PhoneNumberBundle\Validator\Constraints\PhoneNumber;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use App\Validator as CustomAssert;
use Override;
use Stringable;

#[Auditable]
#[ORM\Entity]
#[ORM\Table(name: '`order`')]
#[ORM\UniqueConstraint(columns: [ 'student_id', 'school_year' ])]
#[UniqueEntity(fields: [ 'student', 'schoolYear' ], message: 'Für dieses Kind gibt es in diesem Schuljahr bereits eine Bestellung.', errorPath: 'schoolYear')]
class Order implements Stringable {

    use IdTrait;
    use UuidTrait;

    public const string SIBLING_IS_STUDENT_ERROR = 'dd789c30-bbdf-4495-a556-ac51656834c0';

    #[ORM\ManyToOne(targetEntity: Student::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Student $student;

    /**
     * The first year of the school year the order is for, so 2026 stands for 2026/27. The order keeps it, as the
     * settings move on to the next school year.
     */
    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\NotNull]
    #[Assert\Range(min: 2000, max: 2099)]
    private int|null $schoolYear = null;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $firstname;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $lastname;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    #[Assert\NotBlank]
    private DateTime $birthday;

    #[ORM\Column(type: Types::STRING, enumType: Gender::class)]
    private Gender $gender = Gender::Other;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $street;

    // The import stores a missing house number as empty, and parents cannot enter one.
    #[ORM\Column(type: Types::STRING)]
    #[Assert\Length(max: 255)]
    private string $houseNumber;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    #[Assert\Range(min: 0, max: 2147483647)]
    private ?int $plz = null;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $city;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $busCompanyCustomerId = null;

    #[ORM\ManyToOne(targetEntity: PaymentInterval::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?PaymentInterval $paymentInterval = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $sgb12 = false;

    #[ORM\ManyToOne(targetEntity: Stop::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Stop $stop = null;

    #[ORM\ManyToOne(targetEntity: School::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?School $publicSchool = null;

    #[ORM\Column(type: Types::FLOAT)]
    #[Assert\GreaterThanOrEqual(0)]
    private float $confirmedDistanceToPublicSchool = 0.0;

    #[ORM\Column(type: Types::FLOAT)]
    #[Assert\GreaterThanOrEqual(0)]
    private float $confirmedDistanceToSchool = 0.0;

    #[ORM\Column(type: Types::STRING)]
    #[Encrypt(
        encryptedPropertyName: 'encryptedIban',
        previewGenerator: IbanPreviewGenerator::class,
        preventEncryptionValuePropertyName: 'preventEncryptionValue'
    )]
    #[Assert\NotBlank(groups: ['iban'])]
    #[Assert\Iban(groups: ['iban'])]
    #[Ignore]
    #[AuditIgnore]
    private string $iban;

    /**
     * Neither the IBAN nor its preview are recorded, as the log is kept unencrypted.
     */
    #[ORM\Column(type: Types::TEXT)]
    #[AuditIgnore]
    private string $encryptedIban;

    #[Ignore]
    private string|null $preventEncryptionValue = null;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $depositorFirstname;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $depositorLastname;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    #[Assert\NotBlank]
    #[CustomAssert\NotAMinor]
    private DateTime $depositorBirthday;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[CustomAssert\Street(plzPropertyPath: 'depositorPlz')]
    private string $depositorStreet;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $depositorHouseNumber;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    #[Assert\NotNull]
    #[Assert\Range(min: 0, max: 2147483647)]
    #[CustomAssert\Plz(countryPropertyName: 'depositorCountry')]
    private int|null $depositorPlz = null;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $depositorCity;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?Country $depositorCountry = null;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[PhoneNumber]
    private string $depositorPhoneNumber;

    #[ORM\Column(type: Types::STRING)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Assert\Email]
    private string $depositorEmail;

    #[ORM\ManyToOne(targetEntity: Ticket::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Ticket $ticket = null;

    #[ORM\ManyToOne(targetEntity: FareLevel::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private FareLevel $fareLevel;

    /**
     * @var Collection<int, StudentSibling>
     */
    #[Assert\Valid]
    #[ORM\OneToMany(targetEntity: StudentSibling::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    private Collection $siblings;

    #[ORM\Column(type: Types::JSON)]
    private array $confirmations = [ ];

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $isIncorrect = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private DateTime|null $lastCheckedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private DateTime|null $accountChangedAt = null;

    /**
     * Where the account was changed, with the same values as the origin in the audit log.
     */
    #[ORM\Column(type: Types::STRING, nullable: true)]
    private string|null $accountChangedVia = null;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    private string|null $accountChangedBy = null;

    /**
     * Parents may delete the order a continuation placed for them, or one they placed themselves. As the continuation
     * may run again, it needs to know which orders of the previous school year it is done with.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private DateTime|null $continuedAt = null;

    /**
     * Where the order was placed, with the same values as the origin in the audit log. Unknown for older orders.
     */
    #[ORM\Column(type: Types::STRING, nullable: true)]
    private string|null $createdVia = null;

    /**
     * The school may know that a student does not need a ticket next year. The new order does not take this over.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: [ 'default' => false ])]
    private bool $excludedFromContinuation = false;

    /**
     * Not stored, as it only tells the new order of a continuation from an order placed by someone.
     */
    #[Ignore]
    private bool $takenAccountChange = false;

    /**
     * Not stored. An origin taken over as unknown stays unknown.
     */
    #[Ignore]
    private bool $takenOrigin = false;

    use TimestampableOnCreateTrait;
    use TimestampableOnUpdateTrait;

    public function __construct() {
        $this->uuid = Uuid::v4()->toString();
        $this->siblings = new ArrayCollection();
    }

    public function getStudent(): Student {
        return $this->student;
    }

    public function setStudent(Student $student): Order {
        $this->student = $student;
        return $this;
    }

    public function getSchoolYear(): ?int {
        return $this->schoolYear;
    }

    public function setSchoolYear(?int $schoolYear): Order {
        // The continuation is done with the order of one school year. Corrected to another, the order is open again.
        if($schoolYear !== $this->schoolYear) {
            $this->continuedAt = null;
        }

        $this->schoolYear = $schoolYear;
        return $this;
    }

    public function getFirstname(): string {
        return $this->firstname;
    }

    public function setFirstname(string $firstname): Order {
        $this->firstname = $firstname;
        return $this;
    }

    public function getLastname(): string {
        return $this->lastname;
    }

    public function setLastname(string $lastname): Order {
        $this->lastname = $lastname;
        return $this;
    }

    public function getBirthday(): DateTime {
        return $this->birthday;
    }

    public function setBirthday(DateTime $birthday): Order {
        $this->birthday = $birthday;
        return $this;
    }

    public function getGender(): Gender {
        return $this->gender;
    }

    public function setGender(Gender $gender): Order {
        $this->gender = $gender;
        return $this;
    }

    public function getStreet(): ?string {
        return $this->street;
    }

    public function setStreet(?string $street): Order {
        $this->street = $street;
        return $this;
    }

    public function getHouseNumber(): ?string {
        return $this->houseNumber;
    }

    public function setHouseNumber(?string $houseNumber): Order {
        $this->houseNumber = $houseNumber;
        return $this;
    }

    public function getPlz(): ?int {
        return $this->plz;
    }

    public function setPlz(?int $plz): Order {
        $this->plz = $plz;
        return $this;
    }

    public function getCity(): ?string {
        return $this->city;
    }

    public function setCity(?string $city): Order {
        $this->city = $city;
        return $this;
    }

    /**
     * The import stores a missing house number as an empty text, which does not tell that the child has moved.
     */
    public function hasAddressOf(Student $student): bool {
        return $this->street === $student->getStreet()
            && $this->city === $student->getCity()
            && (!$this->houseNumber || !$student->getHouseNumber() || $this->houseNumber === $student->getHouseNumber())
            && ($this->plz === null || $student->getPlz() === null || $this->plz === $student->getPlz());
    }

    public function getBusCompanyCustomerId(): ?string {
        return $this->busCompanyCustomerId;
    }

    public function setBusCompanyCustomerId(?string $busCompanyCustomerId): Order {
        $this->busCompanyCustomerId = $busCompanyCustomerId;
        return $this;
    }

    public function getPaymentInterval(): ?PaymentInterval {
        return $this->paymentInterval;
    }

    public function setPaymentInterval(?PaymentInterval $paymentInterval): Order {
        $this->paymentInterval = $paymentInterval;
        return $this;
    }

    public function isSgb12(): bool {
        return $this->sgb12;
    }

    public function setSgb12(bool $sgb12): Order {
        $this->sgb12 = $sgb12;
        return $this;
    }

    public function getStop(): ?Stop {
        return $this->stop;
    }

    public function setStop(?Stop $stop): Order {
        $this->stop = $stop;
        return $this;
    }

    public function getPublicSchool(): ?School {
        return $this->publicSchool;
    }

    public function setPublicSchool(?School $publicSchool): Order {
        $this->publicSchool = $publicSchool;
        return $this;
    }

    public function getConfirmedDistanceToPublicSchool(): float {
        return $this->confirmedDistanceToPublicSchool;
    }

    public function setConfirmedDistanceToPublicSchool(float $confirmedDistanceToPublicSchool): Order {
        $this->confirmedDistanceToPublicSchool = DistanceUtils::round($confirmedDistanceToPublicSchool);
        return $this;
    }

    public function getConfirmedDistanceToSchool(): float {
        return $this->confirmedDistanceToSchool;
    }

    public function setConfirmedDistanceToSchool(float $confirmedDistanceToSchool): Order {
        $this->confirmedDistanceToSchool = DistanceUtils::round($confirmedDistanceToSchool);
        return $this;
    }

    public function getIban(): string {
        return $this->iban;
    }

    public function setIban(string $iban): Order {
        $this->iban = $iban;
        return $this;
    }

    public function getEncryptedIban(): string {
        return $this->encryptedIban;
    }

    public function setEncryptedIban(string $encryptedIban): Order {
        $this->encryptedIban = $encryptedIban;
        return $this;
    }

    public function getPreventEncryptionValue(): ?string {
        return $this->preventEncryptionValue;
    }

    public function setPreventEncryptionValue(?string $preventEncryptionValue): Order {
        $this->preventEncryptionValue = $preventEncryptionValue;
        return $this;
    }

    public function getDepositorFirstname(): string {
        return $this->depositorFirstname;
    }

    public function setDepositorFirstname(string $depositorFirstname): Order {
        $this->depositorFirstname = $depositorFirstname;
        return $this;
    }

    public function getDepositorLastname(): string {
        return $this->depositorLastname;
    }

    public function setDepositorLastname(string $depositorLastname): Order {
        $this->depositorLastname = $depositorLastname;
        return $this;
    }

    public function getDepositorBirthday(): DateTime {
        return $this->depositorBirthday;
    }

    public function setDepositorBirthday(DateTime $depositorBirthday): Order {
        $this->depositorBirthday = $depositorBirthday;
        return $this;
    }

    public function getDepositorStreet(): string {
        return $this->depositorStreet;
    }

    public function setDepositorStreet(string $depositorStreet): Order {
        $this->depositorStreet = $depositorStreet;
        return $this;
    }

    public function getDepositorHouseNumber(): string {
        return $this->depositorHouseNumber;
    }

    public function setDepositorHouseNumber(string $depositorHouseNumber): Order {
        $this->depositorHouseNumber = $depositorHouseNumber;
        return $this;
    }

    public function getDepositorPlz(): int|null {
        return $this->depositorPlz;
    }

    public function setDepositorPlz(int|null $depositorPlz): Order {
        $this->depositorPlz = $depositorPlz;
        return $this;
    }

    public function getDepositorCity(): string {
        return $this->depositorCity;
    }

    public function setDepositorCity(string $depositorCity): Order {
        $this->depositorCity = $depositorCity;
        return $this;
    }

    public function getDepositorCountry(): ?Country {
        return $this->depositorCountry;
    }

    public function setDepositorCountry(?Country $depositorCountry): Order {
        $this->depositorCountry = $depositorCountry;
        return $this;
    }

    public function getDepositorPhoneNumber(): string {
        return $this->depositorPhoneNumber;
    }

    public function setDepositorPhoneNumber(string $depositorPhoneNumber): Order {
        $this->depositorPhoneNumber = $depositorPhoneNumber;
        return $this;
    }

    public function getDepositorEmail(): string {
        return $this->depositorEmail;
    }

    public function setDepositorEmail(string $depositorEmail): Order {
        $this->depositorEmail = $depositorEmail;
        return $this;
    }

    public function getTicket(): ?Ticket {
        return $this->ticket;
    }

    public function setTicket(?Ticket $ticket): Order {
        $this->ticket = $ticket;
        return $this;
    }

    public function getFareLevel(): FareLevel {
        return $this->fareLevel;
    }

    public function setFareLevel(FareLevel $fareLevel): Order {
        $this->fareLevel = $fareLevel;
        return $this;
    }

    /**
     * @return Collection<StudentSibling>
     */
    public function getSiblings(): Collection {
        return $this->siblings;
    }

    public function addSibling(StudentSibling $sibling): void {
        $sibling->setOrder($this);
        $this->siblings->add($sibling);
    }

    public function removeSibling(StudentSibling $sibling): void {
        $this->siblings->removeElement($sibling);
    }

    /**
     * Each sibling counts for the ticket, so neither the student nor a sibling listed twice may count.
     */
    #[Assert\Callback]
    public function validateSiblings(ExecutionContextInterface $context): void {
        $listed = [ ];

        foreach($this->siblings as $key => $sibling) {
            $path = sprintf('siblings[%s].%s', $key, $sibling->getStudentAtSchool() !== null ? 'studentAtSchool' : 'firstname');

            if(isset($this->student) && $sibling->refersTo($this->student)) {
                $context->buildViolation('The student cannot be listed as their own sibling.')
                    ->atPath($path)
                    ->setCode(self::SIBLING_IS_STUDENT_ERROR)
                    ->addViolation();
                continue;
            }

            foreach($listed as $other) {
                if($other->isSameChildAs($sibling)) {
                    $context->buildViolation('The sibling is listed more than once.')
                        ->atPath($path)
                        ->setCode(Assert\Unique::IS_NOT_UNIQUE)
                        ->addViolation();
                    continue 2;
                }
            }

            $listed[] = $sibling;
        }
    }

    public function getConfirmations(): array {
        return $this->confirmations;
    }

    public function setConfirmations(array $confirmations): Order {
        $this->confirmations = $confirmations;
        return $this;
    }

    public function isIncorrect(): bool {
        return $this->isIncorrect;
    }

    public function setIsIncorrect(bool $isIncorrect): Order {
        $this->isIncorrect = $isIncorrect;
        return $this;
    }

    public function getLastCheckedAt(): ?DateTime {
        return $this->lastCheckedAt;
    }

    public function setLastCheckedAt(?DateTime $lastCheckedAt): Order {
        $this->lastCheckedAt = $lastCheckedAt;
        return $this;
    }

    public function getAccountChangedAt(): ?DateTime {
        return $this->accountChangedAt;
    }

    public function setAccountChangedAt(?DateTime $accountChangedAt): Order {
        $this->accountChangedAt = $accountChangedAt;
        return $this;
    }

    public function getAccountChangedVia(): ?string {
        return $this->accountChangedVia;
    }

    public function setAccountChangedVia(?string $accountChangedVia): Order {
        $this->accountChangedVia = $accountChangedVia;
        return $this;
    }

    public function getAccountChangedBy(): ?string {
        return $this->accountChangedBy;
    }

    public function setAccountChangedBy(?string $accountChangedBy): Order {
        $this->accountChangedBy = $accountChangedBy;
        return $this;
    }

    public function getContinuedAt(): ?DateTime {
        return $this->continuedAt;
    }

    public function setContinuedAt(?DateTime $continuedAt): Order {
        $this->continuedAt = $continuedAt;
        return $this;
    }

    public function getCreatedVia(): ?string {
        return $this->createdVia;
    }

    public function setCreatedVia(?string $createdVia): Order {
        $this->createdVia = $createdVia;
        return $this;
    }

    /**
     * Takes the origin from another order, even if it is unknown there.
     */
    public function takeOriginFrom(Order $order): Order {
        $this->createdVia = $order->getCreatedVia();
        $this->takenOrigin = true;
        return $this;
    }

    public function hasTakenOrigin(): bool {
        return $this->takenOrigin;
    }

    /**
     * The school decides on orders it places through the API, so nobody else has to complete them.
     */
    #[Ignore]
    public function isPlacedThroughApi(): bool {
        return $this->createdVia === AuditSecurityProvider::Api;
    }

    /**
     * Only the school has access to the API and the admin area. The origin of older orders is unknown.
     */
    #[Ignore]
    public function isPlacedBySchool(): bool {
        return $this->isPlacedThroughApi() || $this->createdVia === AuditSecurityProvider::Admin;
    }

    public function isExcludedFromContinuation(): bool {
        return $this->excludedFromContinuation;
    }

    public function setExcludedFromContinuation(bool $excludedFromContinuation): Order {
        $this->excludedFromContinuation = $excludedFromContinuation;
        return $this;
    }

    /**
     * Takes the last change of the account from another order, even if it is unknown there.
     */
    public function takeAccountChangeFrom(Order $order): Order {
        $this->accountChangedAt = $order->getAccountChangedAt();
        $this->accountChangedVia = $order->getAccountChangedVia();
        $this->accountChangedBy = $order->getAccountChangedBy();
        $this->takenAccountChange = true;
        return $this;
    }

    public function hasTakenAccountChange(): bool {
        return $this->takenAccountChange;
    }

    /**
     * Names the order in the audit log, whose entry of a deleted order keeps nothing else.
     */
    #[Override]
    public function __toString(): string {
        $schoolYear = $this->schoolYear === null ? '' : sprintf('%d/%02d', $this->schoolYear, ($this->schoolYear + 1) % 100);

        return sprintf('%s, %s (%s)', $this->lastname ?? '', $this->firstname ?? '', $schoolYear);
    }
}
