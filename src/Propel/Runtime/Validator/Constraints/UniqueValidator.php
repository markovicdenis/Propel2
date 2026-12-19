<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Validator\Constraints;

use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

use function get_debug_type;
use function in_array;
use function is_object;
use function method_exists;
use function sprintf;

class UniqueValidator extends ConstraintValidator
{
    /**
     * @param mixed $value
     * @param \Propel\Runtime\Validator\Constraints\Unique $constraint
     *
     * @throws \Propel\Runtime\Exception\LogicException When the validated object is not a Propel model
     *
     * @return void
     */
    public function validate($value, Constraint $constraint): void
    {
        if ($value === null) {
            return;
        }

        $className = $this->context->getClassName();
        $tableMap = $className::TABLE_MAP;
        $queryClass = $className . 'Query';
        $filter = sprintf('filterBy%s', $tableMap::translateFieldName($this->context->getPropertyName(), TableMap::TYPE_FIELDNAME, TableMap::TYPE_PHPNAME));
        $matches = $queryClass::create()->$filter($value);

        $columnName = sprintf('%s.%s', $tableMap::TABLE_NAME, $this->context->getPropertyName());

        $object = $this->context->getObject();
        if (!is_object($object) || !method_exists($object, 'isNew') || !method_exists($object, 'isModified') || !method_exists($object, 'getModifiedColumns')) {
            throw new LogicException(sprintf('The Unique constraint validates Propel models only, got %s.', get_debug_type($object)));
        }

        if ($object->isNew() && $matches->count() > 0) {
            $this->context->addViolation($constraint->message);
        } elseif ($object->isModified() && $matches->count() > (in_array($columnName, $object->getModifiedColumns(), true) ? 0 : 1)) {
            $this->context->addViolation($constraint->message);
        }
    }
}
