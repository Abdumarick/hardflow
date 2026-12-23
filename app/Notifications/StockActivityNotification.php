<?php

namespace App\Notifications;

use App\Models\Sale;
use Illuminate\Notifications\Notification;

class StockActivityNotification extends Notification
{
    public function __construct(private Sale $sale, private string $event) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'business_id' => $this->sale->business_id, 'branch_id' => $this->sale->branch_id,
            'sale_id' => $this->sale->public_id, 'number' => $this->sale->sale_number,
            'event' => $this->event, 'action_type' => 'stock.'.$this->event,
            'message' => $this->sale->sale_number.' · '.__('stock.'.$this->event),
        ];
    }
}
