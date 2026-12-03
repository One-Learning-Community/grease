<?php

namespace Grease\Serialized;

use RuntimeException;

/**
 * Raised when a query or model uses something the serialized path doesn't reproduce exactly.
 * {@see SerializedQuery} catches it and runs the ordinary Eloquent path instead (or rethrows in
 * strict mode), so output is always identical; the query just isn't faster.
 */
class Fallback extends RuntimeException {}
