<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Validator\Constraints;

use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraints\Date as SymfonyDateConstraint;

class Date extends SymfonyDateConstraint
{
    /**
     * @var string
     */
    public $column = '';

    /**
     * Adds the column to Symfony's arguments, so that it can be given by name.
     *
     * @param array<string, mixed>|null $options Refused by Symfony Validator 8.
     * @param string|null $message
     * @param array<string>|null $groups
     * @param mixed $payload
     * @param string|null $column
     */
    #[HasNamedArguments]
    public function __construct(?array $options = null, ?string $message = null, ?array $groups = null, mixed $payload = null, ?string $column = null)
    {
        parent::__construct($options, $message, $groups, $payload);

        $this->column = $column ?? $this->column;
    }
}
