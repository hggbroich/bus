<?php

namespace App\Api;

use App\Entity\Country;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Student;
use App\Repository\CountryRepositoryInterface;
use App\Repository\SchoolRepositoryInterface;
use App\Repository\StopRepositoryInterface;
use App\Repository\StudentRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Finds what the school references by the key it knows. A key the portal does not know is reported at the field sent,
 * so the school sees which reference failed.
 */
readonly class ReferenceResolver {

    public const string AMBIGUOUS_SCHOOL_NUMBER_ERROR = '2a54bc68-7d52-4b0b-bcd9-78c8081d2831';

    public function __construct(
        private CountryRepositoryInterface $countryRepository,
        private SchoolRepositoryInterface $schoolRepository,
        private StopRepositoryInterface $stopRepository,
        private StudentRepositoryInterface $studentRepository,
        private EntityManagerInterface $em
    ) {

    }

    public function country(string $isoCode, string $path, ConstraintViolationList $violations): Country|null {
        return $this->found($this->countryRepository->findOneByIsoCode($isoCode), 'Dieses Land kennt das Portal nicht.', $path, $violations);
    }

    public function stop(string $externalId, string $path, ConstraintViolationList $violations): Stop|null {
        return $this->found($this->stopRepository->findOneByExternalId($externalId), 'Diese Haltestelle kennt das Portal nicht.', $path, $violations);
    }

    public function student(string $externalId, string $path, ConstraintViolationList $violations): Student|null {
        return $this->found($this->studentRepository->findOneByExternalId($externalId), 'Diesen Schüler kennt das Portal nicht.', $path, $violations);
    }

    /**
     * The school number is not unique in the portal. A number of two schools is reported, as the portal cannot choose.
     */
    public function school(int $schoolNumber, string $path, ConstraintViolationList $violations): School|null {
        $schools = $this->schoolRepository->findAllBySchoolNumber($schoolNumber);

        if(count($schools) > 1) {
            $violations->add(ApiValues::violation('Diese Schulnummer gibt es im Portal mehrfach.', $path, self::AMBIGUOUS_SCHOOL_NUMBER_ERROR));
            return null;
        }

        return $this->found($schools[0] ?? null, 'Diese Schule kennt das Portal nicht.', $path, $violations);
    }

    /**
     * Catalogs of the portal, such as tickets, have no key of their own, so the school sends their id as in reading.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    public function byId(string $class, int $id, string $message, string $path, ConstraintViolationList $violations): object|null {
        return $this->found($this->em->find($class, $id), $message, $path, $violations);
    }

    /**
     * @template T of object
     * @param T|null $entity
     * @return T|null
     */
    private function found(object|null $entity, string $message, string $path, ConstraintViolationList $violations): object|null {
        if($entity === null) {
            $violations->add(ApiValues::violation($message, $path, Choice::NO_SUCH_CHOICE_ERROR));
        }

        return $entity;
    }
}
