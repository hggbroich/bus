<?php

namespace App\Api;

use App\Entity\Order;
use App\Entity\Student;
use Override;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Adds the checksum wherever the API returns an order or a student, so the school can send it back when it writes.
 */
class ChecksumNormalizer implements NormalizerInterface, NormalizerAwareInterface {

    use NormalizerAwareTrait;

    private const string NORMALIZED = 'checksum_normalized';

    public function __construct(
        private readonly Checksum $checksum
    ) {

    }

    #[Override]
    public function normalize(mixed $data, ?string $format = null, array $context = []): array {
        $context[self::NORMALIZED][spl_object_id($data)] = true;

        $normalized = $this->normalizer->normalize($data, $format, $context);
        $normalized['checksum'] = $data instanceof Order ? $this->checksum->forOrder($data) : $this->checksum->forStudent($data);

        return $normalized;
    }

    #[Override]
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool {
        return ($data instanceof Order || $data instanceof Student) && !isset($context[self::NORMALIZED][spl_object_id($data)]);
    }

    #[Override]
    public function getSupportedTypes(?string $format): array {
        return [
            Order::class => false,
            Student::class => false
        ];
    }
}
