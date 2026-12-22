<?php

namespace App\Grade\Followup;

use App\Settings\OrderSettings;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

readonly class FollowupGradeResolver {

    /**
     * @param StrategyInterface[] $strategies
     * @param OrderSettings $orderSettings
     */
    public function __construct(
        #[AutowireIterator(StrategyInterface::AUTOCONFIGURE_TAG)] private iterable $strategies,
        private OrderSettings $orderSettings
    ) {

    }

    /**
     * Schools have classes a strategy does not know, such as those for newly arrived students. They keep their name,
     * so that these students can order as well.
     *
     * @return string|null The grade of the next school year or null if the student is in the last grade.
     */
    public function resolveFollowupGrade(string|null $grade): string|null {
        foreach($this->strategies as $strategy) {
            if(get_class($strategy) === $this->orderSettings->followUpStrategy) {
                try {
                    return $strategy->resolveFollowupGrade($grade);
                } catch(InvalidArgumentException) {
                    return $grade;
                }
            }
        }

        return $grade;
    }
}
