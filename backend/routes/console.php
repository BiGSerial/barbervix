<?php

use Illuminate\Support\Facades\Schedule;

// Retenção dos convites de equipe (1.1c, C19). Em produção, o agendador precisa estar rodando.
Schedule::command('barbervix:prune-invitations')->dailyAt('03:30');

// Retenção dos pedidos de folga (1.19, inventário T26).
Schedule::command('barbervix:prune-time-off')->dailyAt('03:40');
Schedule::command('barbervix:finance-recurring')->dailyAt('03:50');
Schedule::command('barbervix:documents-purge')->dailyAt('04:10');
Schedule::command('barbervix:exports-purge')->dailyAt('04:20');
Schedule::command('barbervix:nfse-recover')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('barbervix:nfse-distribution')->hourly()->withoutOverlapping();
Schedule::command('barbervix:checkout-reconcile')->everyMinute()->withoutOverlapping();
Schedule::command('barbervix:prune-email-tokens')->hourly();
// 1.38: cobranças do mês e consumo das barbearias (painel BarberVix).
Schedule::command('barbervix:billing-generate')->dailyAt('05:00');
Schedule::command('barbervix:usage-collect')->hourlyAt(5)->withoutOverlapping();
Schedule::command('barbervix:usage-collect --snapshot')->dailyAt('02:30')->withoutOverlapping();
// 1.39: exclusão definitiva das barbearias com prazo vencido.
Schedule::command('barbervix:organizations-purge')->hourlyAt(20)->withoutOverlapping();
