<?php

namespace App\Enums;

enum OrderSource: string
{
    /** Created by staff on the Orders page. */
    case Manual = 'manual';
    /** Created by staff from a conversation. */
    case Inbox = 'inbox';
    /** Suggested by AI extraction; always starts as a draft. */
    case Ai = 'ai';
    /** Submitted by a customer on a hosted order form. */
    case Form = 'form';
}
