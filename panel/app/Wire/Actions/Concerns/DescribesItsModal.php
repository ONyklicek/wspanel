<?php

namespace App\Wire\Actions\Concerns;

/**
 * A page's own button has no record, and WireStack leaves out a description
 * computed by a closure then: the modal opened without its explanation.
 */
trait DescribesItsModal
{
    public function getModalDescription(mixed $context = null): ?string
    {
        if ($context === null && $this->modalDescriptionCallback !== null
            && (new \ReflectionFunction($this->modalDescriptionCallback))->getNumberOfRequiredParameters() === 0) {
            return ($this->modalDescriptionCallback)();
        }

        return parent::getModalDescription($context);
    }
}
