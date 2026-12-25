<?php

declare(strict_types=1);

// A prepend file for bin/strain (RunCommandTest): it declares the configuration class before Composer's autoloader
// can, without the method bin/strain calls first, so that bin/strain ends with a fatal error of its own (an uncaught
// Error) before any worker starts.

namespace Strain\Config;

final class InfectionConfig
{
}
