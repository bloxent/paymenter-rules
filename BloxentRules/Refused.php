<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use DomainException;

/** Something a rule cannot do. The words are for the owner. */
class Refused extends DomainException {}
