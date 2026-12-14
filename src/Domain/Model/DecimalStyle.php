<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * The decimal separator of a locale for amount input and display.
 */
enum DecimalStyle: string
{
    /** `100,01` (es, ca, eu, gl, fr, pt). */
    case Comma = ',';
    /** `100.01` (en). */
    case Dot = '.';
}
