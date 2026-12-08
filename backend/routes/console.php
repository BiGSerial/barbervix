<?php

use Illuminate\Support\Facades\Schedule;

// Retenção dos convites de equipe (1.1c, C19). Em produção, o agendador precisa estar rodando.
Schedule::command('barbervix:prune-invitations')->dailyAt('03:30');
