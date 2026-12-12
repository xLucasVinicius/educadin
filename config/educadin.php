<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Donos do sistema
    |--------------------------------------------------------------------------
    |
    | E-mails (separados por vírgula, em ADMIN_EMAILS no .env) que são donos do
    | sistema: sempre têm acesso ao painel de admin e são os únicos que podem
    | dar ou tirar o acesso de admin de outras pessoas. O e-mail precisa estar
    | verificado para valer.
    |
    */

    'owner_emails' => array_values(array_unique(array_filter(array_map(
        fn (string $email) => strtolower(trim($email)),
        [...explode(',', (string) env('ADMIN_EMAILS', '')), (string) env('OWNER_EMAIL', '')],
    )))),

    /*
    |--------------------------------------------------------------------------
    | Perfil fixo do dono (id 1)
    |--------------------------------------------------------------------------
    |
    | O seeder cria este usuário com id 1 a partir do .env (OWNER_NAME,
    | OWNER_EMAIL e OWNER_PASSWORD). A senha nunca fica gravada no código.
    |
    */

    'owner' => [
        'name' => env('OWNER_NAME', 'Dono'),
        'email' => env('OWNER_EMAIL'),
        'password' => env('OWNER_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Planos
    |--------------------------------------------------------------------------
    |
    | Conteúdo da tela "Planos". POR ENQUANTO SÃO INFORMAÇÕES FICTÍCIAS: as
    | vantagens e os preços ainda vão ser definidos. Para atualizar, basta
    | editar os textos abaixo (nenhuma outra parte do app precisa mudar).
    |
    | - free.features: o que o plano Gratuito oferece.
    | - premium.features: o que só o Premium desbloqueia (além do Gratuito).
    |
    */

    'plans' => [
        'free' => [
            'name' => 'Gratuito',
            'price' => 'R$ 0',
            'period' => 'para sempre',
            'description' => 'O essencial para organizar suas finanças.',
            'limits' => ['accounts' => 3, 'cards' => 2, 'recurring' => 3, 'installments' => 12, 'history' => false, 'investments' => false],
            'features' => [
                'Até 3 contas',
                'Até 2 cartões',
                'Lançamentos de receitas e despesas',
                'Até 3 lançamentos recorrentes ativos',
                'Compras parceladas em até 12x',
                'Fatura do cartão e transferências entre contas',
                'Painel com resumo do mês',
                'Desempenho do mês e do ano atuais',
            ],
        ],
        'premium' => [
            'name' => 'Premium',
            'price' => 'R$ 19,90',
            'period' => 'por mês',
            'description' => 'Sem limites e com ferramentas extras.',
            'limits' => ['accounts' => null, 'cards' => null, 'recurring' => null, 'installments' => 24, 'history' => true, 'investments' => true],
            'features' => [
                'Contas e cartões ilimitados',
                'Lançamentos recorrentes ilimitados',
                'Compras parceladas em até 24x',
                'Desempenho com todo o histórico',
                'Investimentos: ações, FIIs, ETFs, BDRs, Stocks em dólar, cripto e renda fixa, com preço médio, cotações e proventos automáticos',
                'Em breve: metas e orçamento por categoria',
                'Em breve: exportar lançamentos para planilha',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Investimentos (em teste)
    |--------------------------------------------------------------------------
    |
    | Cotações da brapi.dev, pensadas para caber no plano grátis (1.000
    | consultas por mês, 1 ativo por consulta):
    | - B3 (ações, FIIs, ETFs, BDRs): catálogo público, sem token, não gasta cota;
    | - Stocks/ETFs em dólar: 1 consulta por ticker em cada horário de cotação;
    | - cripto: 1 consulta por horário (todas as moedas juntas);
    | - dólar, Selic e IPCA: 3 consultas por dia útil (para todos);
    | - proventos (ações e FIIs): 1 consulta por ticker por semana.
    | Conta de uma carteira de 33 ativos (11 ações, 8 FIIs, 9 Stocks,
    | 2 cripto, 2 ETFs, 1 renda fixa), 22 dias úteis: 9×2×22 + 2×22 + 3×22
    | + 19×4,3 ≈ 590 consultas, mais as feitas na hora pelos formulários.
    |
    */

    'investments' => [
        'quote_times' => array_values(array_filter(array_map('trim', explode(',', (string) env('BRAPI_QUOTE_TIMES', '12:30,18:30'))))),
        // Proventos automáticos: dia da semana (0 = domingo … 6 = sábado) e horário (Brasília).
        'dividends_day' => (int) env('BRAPI_DIVIDENDS_DAY', 6),
        'dividends_time' => (string) env('BRAPI_DIVIDENDS_TIME', '08:00'),
        // Dólar, Selic e IPCA do dia (dias úteis, Brasília).
        'rates_time' => (string) env('BRAPI_RATES_TIME', '18:45'),
    ],

];
