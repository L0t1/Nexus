<?php

namespace App\Channels;

use RuntimeException;

/** A connection attempt failed with a message that is safe to show the merchant. */
class ChannelConnectionException extends RuntimeException {}
