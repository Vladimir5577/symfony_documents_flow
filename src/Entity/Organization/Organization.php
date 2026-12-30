<?php

namespace App\Entity\Organization;

use App\Enum\Organization\OrganizationType;
use App\Enum\Organization\TaxType;
use App\Repository\Organization\OrganizationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: OrganizationRepository::class)]
#[ORM\Table(name: 'organization')]
#[ORM\UniqueConstraint(name: 'uniq_organization_onec_guid', columns: ['onec_guid'])]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt', timeAware: false, hardDelete: false)]
#[UniqueEntity(
    fields: ['name'],
    message: 'Организация с таким полным названием уже существует.',
    repositoryMethod: 'findOneByFullName',
    ignoreNull: false
)]
class Organization
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'discriminator', type: Types::STRING, length: 32, enumType: OrganizationType::class)]
    private OrganizationType $type = OrganizationType::ORGANIZATION;

    #[ORM\Column(name: 'short_name', length: 255)]
    #[Assert\NotBlank(message: 'Название обязательно для заполнения.')]
    #[Assert\Length(
        min: 2,
        max: 255,
        minMessage: 'Название должно содержать минимум {{ limit }} символа.',
        maxMessage: 'Название не должно превышать {{ limit }} символов.'
    )]
    private ?string $name = null;

    #[ORM\Column(name: 'full_name', length: 255, nullable: true)]
    private ?string $fullName = null;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'childOrganizations')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?self $parent = null;

    /** @var Collection<int, self> */
    #[ORM\OneToMany(mappedBy: 'parent', targetEntity: self::class)]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $childOrganizations;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'legal_address', length: 255, nullable: true)]
    #[Assert\Length(
        max: 255,
        maxMessage: 'Юридический адрес не должен превышать {{ limit }} символов.'
    )]
    private ?string $legalAddress = null;

    #[ORM\Column(name: 'actual_address', length: 255, nullable: true)]
    #[Assert\Length(
        max: 255,
        maxMessage: 'Фактический адрес не должен превышать {{ limit }} символов.'
    )]
    private ?string $actualAddress = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(
        max: 100,
        maxMessage: 'Телефон не должен превышать {{ limit }} символов.'
    )]
    private ?string $phone = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Email(message: 'Email имеет неверный формат.')]
    #[Assert\Length(
        max: 100,
        maxMessage: 'Email не должен превышать {{ limit }} символов.'
    )]
    #[Assert\NotBlank(allowNull: true)]
    private ?string $email = null;

    #[ORM\Column(length: 12, nullable: true)]
    #[Assert\Length(max: 12, maxMessage: 'ИНН не более {{ limit }} символов.')]
    #[Assert\Regex(pattern: '/^\d{10}$|^\d{12}$/', message: 'ИНН должен содержать 10 или 12 цифр.')]
    private ?string $inn = null;

    #[ORM\Column(length: 9, nullable: true)]
    #[Assert\Length(max: 9, maxMessage: 'КПП не более {{ limit }} символов.')]
    #[Assert\Regex(pattern: '/^\d{9}$/', message: 'КПП должен содержать 9 цифр.')]
    private ?string $kpp = null;

    #[ORM\Column(length: 15, nullable: true)]
    #[Assert\Length(max: 15, maxMessage: 'ОГРН/ОГРНИП не более {{ limit }} символов.')]
    #[Assert\Regex(pattern: '/^\d{13}$|^\d{15}$/', message: 'ОГРН — 13 цифр, ОГРНИП — 15 цифр.')]
    private ?string $ogrn = null;

    #[ORM\Column(name: 'registration_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $registrationDate = null;

    #[ORM\Column(name: 'registration_organ', length: 500, nullable: true)]
    #[Assert\Length(max: 500, maxMessage: 'Орган регистрации не более {{ limit }} символов.')]
    private ?string $registrationOrgan = null;

    #[ORM\Column(name: 'bank_name', length: 255, nullable: true)]
    #[Assert\Length(max: 255, maxMessage: 'Наименование банка не более {{ limit }} символов.')]
    private ?string $bankName = null;

    #[ORM\Column(length: 9, nullable: true)]
    #[Assert\Length(max: 9, maxMessage: 'БИК — 9 цифр.')]
    #[Assert\Regex(pattern: '/^\d{9}$/', message: 'БИК должен содержать 9 цифр.')]
    private ?string $bik = null;

    #[ORM\Column(name: 'bank_account', length: 20, nullable: true)]
    #[Assert\Length(max: 20, maxMessage: 'Расчётный счёт — 20 цифр.')]
    #[Assert\Regex(pattern: '/^\d{20}$/', message: 'Расчётный счёт должен содержать 20 цифр.')]
    private ?string $bankAccount = null;

    #[ORM\Column(name: 'tax_type', type: Types::STRING, length: 50, nullable: true, enumType: TaxType::class)]
    private ?TaxType $taxType = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    #[Gedmo\Timestampable(on: 'create')]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    #[Gedmo\Timestampable]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'deleted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'onec_guid', type: Types::GUID, nullable: true)]
    private ?string $onecGuid = null;

    #[ORM\Column(name: 'onec_synced_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $onecSyncedAt = null;

    public function __construct(OrganizationType $type = OrganizationType::ORGANIZATION)
    {
        $this->type = $type;
        $this->childOrganizations = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): OrganizationType
    {
        return $this->type;
    }

    public function setType(OrganizationType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function isOrganization(): bool
    {
        return $this->type === OrganizationType::ORGANIZATION;
    }

    public function isFilial(): bool
    {
        return $this->type === OrganizationType::FILIAL;
    }

    public function isDepartment(): bool
    {
        return $this->type === OrganizationType::DEPARTMENT;
    }

    public function hasDetails(): bool
    {
        return $this->type !== OrganizationType::DEPARTMENT;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getFullName(): ?string
    {
        return $this->fullName;
    }

    public function setFullName(?string $fullName): static
    {
        $this->fullName = $fullName;

        return $this;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): static
    {
        $this->parent = $parent;

        return $this;
    }

    /**
     * Путь от корня дерева до этой организации: «Головная / Филиал / Департамент».
     *
     * Ограничение глубины — защита от зацикленного parent: связь допускает любой
     * узел, и битые данные иначе повесили бы запрос.
     */
    public function getPath(string $separator = ' / ', int $maxDepth = 10): string
    {
        $names = [(string) $this->getName()];

        $current = $this->getParent();
        $depth = 0;
        while ($current !== null && $depth < $maxDepth) {
            array_unshift($names, (string) $current->getName());
            $current = $current->getParent();
            ++$depth;
        }

        return implode($separator, array_filter($names, static fn (string $name): bool => $name !== ''));
    }

    /** @return Collection<int, self> */
    public function getChildOrganizations(): Collection
    {
        return $this->childOrganizations;
    }

    public function addChildOrganization(self $childOrganization): static
    {
        if (!$this->childOrganizations->contains($childOrganization)) {
            $this->childOrganizations->add($childOrganization);
            $childOrganization->setParent($this);
        }

        return $this;
    }

    public function removeChildOrganization(self $childOrganization): static
    {
        if ($this->childOrganizations->removeElement($childOrganization)) {
            if ($childOrganization->getParent() === $this) {
                $childOrganization->setParent(null);
            }
        }

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): static
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }

    public function getOnecGuid(): ?string
    {
        return $this->onecGuid;
    }

    public function setOnecGuid(?string $onecGuid): static
    {
        $this->onecGuid = $onecGuid;

        return $this;
    }

    public function getOnecSyncedAt(): ?\DateTimeImmutable
    {
        return $this->onecSyncedAt;
    }

    public function setOnecSyncedAt(?\DateTimeImmutable $onecSyncedAt): static
    {
        $this->onecSyncedAt = $onecSyncedAt;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getLegalAddress(): ?string
    {
        return $this->legalAddress;
    }

    public function setLegalAddress(?string $legalAddress): static
    {
        $this->legalAddress = $legalAddress;

        return $this;
    }

    public function getActualAddress(): ?string
    {
        return $this->actualAddress;
    }

    public function setActualAddress(?string $actualAddress): static
    {
        $this->actualAddress = $actualAddress;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $this->phone = $phone;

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

    /**
     * Реквизиты и банк — только у организаций и филиалов.
     * У департамента эти методы возвращают null / no-op.
     */
    public function getInn(): ?string
    {
        return $this->hasDetails() ? $this->inn : null;
    }

    public function setInn(?string $inn): static
    {
        if ($this->hasDetails()) {
            $this->inn = $inn;
        }

        return $this;
    }

    public function getKpp(): ?string
    {
        return $this->hasDetails() ? $this->kpp : null;
    }

    public function setKpp(?string $kpp): static
    {
        if ($this->hasDetails()) {
            $this->kpp = $kpp;
        }

        return $this;
    }

    public function getOgrn(): ?string
    {
        return $this->hasDetails() ? $this->ogrn : null;
    }

    public function setOgrn(?string $ogrn): static
    {
        if ($this->hasDetails()) {
            $this->ogrn = $ogrn;
        }

        return $this;
    }

    public function getRegistrationDate(): ?\DateTimeImmutable
    {
        return $this->hasDetails() ? $this->registrationDate : null;
    }

    public function setRegistrationDate(?\DateTimeImmutable $registrationDate): static
    {
        if ($this->hasDetails()) {
            $this->registrationDate = $registrationDate;
        }

        return $this;
    }

    public function getRegistrationOrgan(): ?string
    {
        return $this->hasDetails() ? $this->registrationOrgan : null;
    }

    public function setRegistrationOrgan(?string $registrationOrgan): static
    {
        if ($this->hasDetails()) {
            $this->registrationOrgan = $registrationOrgan;
        }

        return $this;
    }

    public function getBankName(): ?string
    {
        return $this->hasDetails() ? $this->bankName : null;
    }

    public function setBankName(?string $bankName): static
    {
        if ($this->hasDetails()) {
            $this->bankName = $bankName;
        }

        return $this;
    }

    public function getBik(): ?string
    {
        return $this->hasDetails() ? $this->bik : null;
    }

    public function setBik(?string $bik): static
    {
        if ($this->hasDetails()) {
            $this->bik = $bik;
        }

        return $this;
    }

    public function getBankAccount(): ?string
    {
        return $this->hasDetails() ? $this->bankAccount : null;
    }

    public function setBankAccount(?string $bankAccount): static
    {
        if ($this->hasDetails()) {
            $this->bankAccount = $bankAccount;
        }

        return $this;
    }

    public function getTaxType(): ?TaxType
    {
        return $this->hasDetails() ? $this->taxType : null;
    }

    public function setTaxType(?TaxType $taxType): static
    {
        if ($this->hasDetails()) {
            $this->taxType = $taxType;
        }

        return $this;
    }

    /**
     * Возвращает корневую организацию (родителя верхнего уровня).
     * В иерархии Организация → Филиал → Департамент корнем всегда является Organization.
     */
    public function getRootOrganization(): self
    {
        $current = $this;
        while ($current->getParent() !== null) {
            $current = $current->getParent();
        }
        if (!$current->isOrganization()) {
            throw new \LogicException('Root unit must be an Organization.');
        }

        return $current;
    }
}
