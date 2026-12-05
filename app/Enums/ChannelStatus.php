<?php

namespace App\Enums;

enum ChannelStatus: string
{
    case Connected = 'connected';
    /** Connected, but the merchant must do something (e.g. reconnect, finish phone registration). */
    case ActionRequired = 'action_required';
    case Disconnected = 'disconnected';
}
