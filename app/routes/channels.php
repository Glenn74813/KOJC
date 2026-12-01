<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', fn ($user, $id) => (string) $user->id === (string) $id);

// Live dashboard updates.
Broadcast::channel('events.{eventId}.live', fn ($user) => $user->can('dashboard.view'));
