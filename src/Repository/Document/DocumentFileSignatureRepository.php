<?php

declare(strict_types=1);

namespace App\Repository\Document;

use App\Entity\Document\DocumentFileSignature;
use App\Entity\Document\File;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentFileSignature>
 */
class DocumentFileSignatureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentFileSignature::class);
    }

    /** @return list<DocumentFileSignature> */
    public function findForFile(File $file): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('u')
            ->join('s.user', 'u')
            ->andWhere('s.file = :file')
            ->setParameter('file', $file)
            ->orderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Подписи нескольких файлов одним запросом, по времени постановки.
     *
     * @param list<File> $files
     * @return array<int, list<string>> file id → «Фамилия Имя»
     */
    public function signerNamesByFile(array $files): array
    {
        if ($files === []) {
            return [];
        }

        $names = [];
        foreach ($this->findForFiles($files) as $signature) {
            $fileId = $signature->getFile()->getId();
            if ($fileId === null) {
                continue;
            }
            $names[$fileId][] = self::signerName($signature->getUser());
        }

        return $names;
    }

    /** @param list<File> $files @return list<DocumentFileSignature> */
    private function findForFiles(array $files): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('u')
            ->join('s.user', 'u')
            ->andWhere('s.file IN (:files)')
            ->setParameter('files', $files)
            ->orderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private static function signerName(User $user): string
    {
        $name = trim($user->getLastname() . ' ' . $user->getFirstname());

        return $name !== '' ? $name : (string) $user->getLogin();
    }
}
