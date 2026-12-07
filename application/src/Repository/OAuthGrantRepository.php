<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OAuthGrant;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthGrant>
 */
class OAuthGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    public function findOneByCode(string $code): ?OAuthGrant
    {
        return $this->findOneBy(['codeHash' => OAuthGrant::hash($code)]);
    }

    public function findOneByAccessToken(string $token): ?OAuthGrant
    {
        return $this->findOneBy(['accessHash' => OAuthGrant::hash($token)]);
    }

    public function findOneByRefreshToken(string $token): ?OAuthGrant
    {
        return $this->findOneBy(['refreshHash' => OAuthGrant::hash($token)]);
    }

    /**
     * Die eingelösten Freigaben eines Benutzers – das, was im Profil als
     * verbundenes Programm steht.
     *
     * @return list<OAuthGrant>
     */
    public function findAktiveForUser(User $user): array
    {
        return $this->createQueryBuilder('g')
            ->join('g.client', 'c')->addSelect('c')
            ->where('g.user = :user')
            ->andWhere('g.refreshHash IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('g.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Räumt Codes weg, die nie eingelöst wurden, und Freigaben, deren
     * Erneuerungstoken abgelaufen ist. Läuft bei jeder neuen Freigabe mit,
     * einen eigenen Cronjob braucht es dafür nicht.
     */
    public function aufraeumen(\DateTimeImmutable $jetzt): void
    {
        $this->createQueryBuilder('g')
            ->delete()
            ->where('(g.refreshHash IS NULL AND g.codeExpiresAt < :jetzt) OR g.refreshExpiresAt < :jetzt')
            ->setParameter('jetzt', $jetzt)
            ->getQuery()
            ->execute();
    }
}
