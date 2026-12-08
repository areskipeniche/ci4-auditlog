# CodeIgniter 4 AuditLog

Pacote para registrar auditoria de operações de modelos em aplicações CodeIgniter 4. Armazena o ator e seu nível de acesso, registra ações CRUD e ações personalizadas, mantém snapshots dos valores e permite reverter alterações compatíveis.

## Recursos

- Auditoria automática de `insert()`, `update()` e `delete()` em modelos que estendem `AuditLog\AuditModel`.
- Trait reutilizável para instrumentar modelos que já estendem outro model, incluindo o `UserModel` do Shield.
- Auditoria de leituras por `find()`, `findAll()` e `first()`, armazenando os IDs consultados, sem copiar os valores lidos.
- Snapshots anteriores e posteriores a alterações.
- Resolvedor configurável para identidade, grupos e nível de acesso, sem dependência obrigatória de Shield.
- Ações personalizadas e busca por ação, tabela, registro, ator e nível de acesso.
- Integração opcional com eventos de autenticação e alterações de grupos/permissões do CodeIgniter Shield.
- Reversão transacional de operações `create`, `update` e `delete`, com proteção contra sobrescrever dados alterados depois.
- Exclusão de campos sensíveis dos snapshots por padrão.
- Dashboard administrativo opcional e somente de leitura, com filtros, paginação e detalhes dos eventos.

## Histórico de versões

### v1.0.9

- Completa a cobertura dos testes automatizados: 100% das 12 classes, 92 métodos e 915 linhas executáveis contabilizadas pelo PHPUnit.
- Amplia os testes de falhas de I/O na exportação CSV e de transações/rollback nas integrações com Settings e Shield.
- Valida a suíte completa com 74 testes e 345 assertions.

### v1.0.8

- Adiciona exportação CSV e JSON dos registros filtrados no dashboard, protegida pela autorização existente e com limite de linhas configurável.
- Permite registrar IP, user-agent e ID de requisição no contexto, com captura desativada por padrão.
- Documenta o agendamento diário da limpeza de logs por cron.

### v1.0.7

- Integra eventos de login, logout, falha de login e registro do CodeIgniter Shield com o histórico de auditoria.
- Audita alterações de grupos e permissões de usuários Shield, preservando valores anteriores e novos na mesma transação.

### v1.0.6

- Corrige a origem dos arquivos usados para medir a cobertura de testes.
- Adiciona o comando Spark `auditlog:prune` para limpar registros expirados conforme `retentionDays`, com opção `--dry-run` para simular a limpeza.

### v1.0.5

- Permite configurar o prefixo das rotas do dashboard e usa o caminho configurado nos links internos.
- Exibe diferenças dos snapshots por campo, identificando campos adicionados, removidos e alterados.

### v1.0.4

- Adiciona dashboard administrativo opcional e somente de leitura, com filtros por ação, tabela, registro, ator, nível de acesso e período.
- Inclui paginação de resultados, consulta de evento por ID e visualização detalhada de snapshots e contexto.
- Mantém o dashboard desabilitado por padrão; exige callback de autorização configurado pela aplicação e rotas protegidas por filtro próprio.
- Envia cabeçalho `Cache-Control: no-store` e escapa os valores exibidos nas views.

### v1.0.3

- `revert()` também aceita models que implementam `AuditLog\AuditableModelInterface`; o template do Shield gera essa implementação automaticamente.
- Leituras de models com retorno `CodeIgniter\Entity\Entity` agora registram corretamente os IDs consultados.
- `search()` aceita uma conexão explícita e pode usar um `DBGroup` configurado; o README documenta as migrations em grupos adicionais.
- Snapshots de atualização/exclusão e reversões usam bloqueio de linha nos drivers compatíveis.
- Inclui testes de integração com banco para snapshots, busca, políticas por tabela, reversão, retenção e Settings.
- Adiciona controles por tabela para desabilitar ações e limitar campos dos snapshots, além de limpeza explícita por retenção.
- Adiciona um handler opcional para auditar gravações síncronas do CodeIgniter Settings.
- Permite desativar a substituição dos templates `make:model` e `shield:model`.

### v1.0.2

- `php spark make:model` passou a gerar models que estendem `AuditLog\AuditModel` por padrão, preservando as opções nativas do gerador.

### v1.0.1

- Adiciona `AuditLog\AuditableModel` para auditar models que já estendem outro model compatível do CodeIgniter.
- `php spark shield:model` gera models com o trait `AuditLog\AuditableModel`, sem substituir os callbacks existentes do Shield.
- Documenta a composição do trait com outros models baseados em `CodeIgniter\Model` e os limites de integrações feitas diretamente por Query Builder.

### v1.0.0

- Primeira versão do pacote, com auditoria CRUD e snapshots de valores em models que estendem `AuditLog\AuditModel`.
- Registra IDs de leituras, ator e nível de acesso; inclui ações personalizadas, busca do histórico e reversão de operações compatíveis.
- Inclui exclusão configurável de campos sensíveis dos snapshots.

## Requisitos

- PHP 8.2 ou superior.
- CodeIgniter 4.7 ou superior.
- Banco configurado no projeto. Para rollback conjunto, as tabelas envolvidas devem usar engine transacional e a mesma conexão.

## Instalação em um projeto CodeIgniter 4

Com o pacote publicado no Packagist:

```bash
composer require areskipeniche/ci4-auditlog:^1.0.9
php spark migrate --all
```

Use no comando Composer o nome efetivamente publicado, especialmente se você alterou o `vendor` no passo anterior. `migrate --all` executa as migrações da aplicação e dos pacotes descobertos pelo CI4. A descoberta de pacotes Composer deve estar habilitada em `Config\Modules` (`discoverInComposer = true`, padrão do CI4).

Configure primeiro o banco da aplicação. Se o projeto usa um grupo de banco diferente para os models auditados, execute as migrations também nesse grupo, por exemplo `php spark migrate -g reporting --all`. A busca usa `searchDatabaseGroup` quando configurado; em aplicações com vários grupos, também é possível passar diretamente a conexão usada pelo model.

## Configuração do ator e das ações

Crie `app/Config/AuditLog.php` para sobrescrever os padrões. O exemplo abaixo usa CodeIgniter Shield; adapte o resolvedor se a aplicação usar outra autenticação:

```php
<?php

namespace Config;

use AuditLog\Config\AuditLog as AuditLogConfig;

class AuditLog extends AuditLogConfig
{
    public function __construct()
    {
        parent::__construct();

        $this->enabledActions = [
            'create',
            'read',
            'update',
            'delete',
            'revert',
            'export',
        ];

        $this->searchDatabaseGroup = 'default';
        $this->disabledActionsByTable = [
            'access_logs' => ['read'],
        ];
        $this->allowedFieldsByTable = [
            'users' => ['id', 'name', 'status'],
        ];
        $this->excludedFieldsByTable = [
            'users' => ['email'],
        ];
        $this->retentionDays = 365;

        $this->actorResolver = static function (): array {
            $user   = auth()->user();
            $groups = $user?->getGroups() ?? [];

            return [
                'id'           => $user?->id,
                'access_level' => $groups[0] ?? null,
                'roles'        => $groups,
            ];
        };
    }
}
```

O resolvedor pode devolver `id`, `access_level` e `roles`. Sem `actorResolver`, a ação ainda é registrada, mas o ator e o nível de acesso ficam nulos. Em execuções CLI, por exemplo, adapte o resolvedor para a ausência de usuário autenticado.

As opções principais são:

| Propriedade | Padrão | Uso |
| --- | --- | --- |
| `tableName` | `audit_logs` | Nome da tabela de auditoria; a migração usa esse valor. |
| `searchDatabaseGroup` | `null` | Grupo usado por `search()` e pela limpeza de retenção quando nenhuma conexão é passada. |
| `enabledActions` | `create`, `read`, `update`, `delete`, `revert` | Ações que serão registradas. Inclua aqui cada ação personalizada. |
| `ignoredTables` | `audit_logs` | Tabelas que não devem ser auditadas. |
| `disabledActionsByTable` | `[]` | Ações globais a desabilitar em tabelas específicas, por exemplo `['users' => ['read']]`. |
| `excludedFields` | Campos de senha, token, chave e segredo | Campos omitidos recursivamente dos snapshots. |
| `excludedFieldsByTable` | `[]` | Campos adicionais omitidos recursivamente em tabelas específicas. |
| `allowedFieldsByTable` | `[]` | Allowlist opcional de campos de primeiro nível por tabela; campos excluídos continuam prevalecendo. |
| `retentionDays` | `0` | Dias de retenção. Zero desativa a limpeza; configure um valor positivo antes de chamar `pruneExpired()` ou o comando de limpeza. |
| `overrideModelGenerators` | `true` | Desative para manter os templates `make:model` e `shield:model` definidos pela aplicação. |
| `dashboardEnabled` | `false` | Habilita o dashboard opcional; as rotas também precisam ser registradas pela aplicação. |
| `dashboardRoutePrefix` | `admin/auditlog` | Prefixo usado nos links do dashboard; registre as rotas da aplicação com o mesmo caminho. |
| `dashboardAuthorizer` | `null` | Closure obrigatória que retorna `true` somente para usuários autorizados a visualizar os logs. |
| `actorResolver` | `null` | Closure que fornece ID, nível de acesso e grupos do ator atual. |
| `shieldAuditEvents` | `[]` | Eventos Shield opcionais: `login`, `logout`, `failedLogin`, `register`, `groupChanges` e `permissionChanges`. |
| `requestContextFields` | `[]` | Campos HTTP opcionais para o contexto: `ip_address`, `user_agent` e `request_id`. Vazio por padrão para evitar coleta incidental de dados pessoais. |
| `dashboardExportMaxRows` | `10000` | Máximo de linhas por exportação do dashboard; filtros mais restritos são necessários quando o resultado excede o limite. |

`search()` aceita uma conexão opcional como terceiro argumento. Isso permite pesquisar no mesmo grupo usado por um model:

```php
$model = model(ProductModel::class);
$entries = service('auditLog')->search([], 100, $model->auditDatabase());
```

Para verificar quantos registros expirados seriam removidos sem alterar os dados, execute:

```bash
php spark auditlog:prune --dry-run
```

Para fazer a limpeza, execute o mesmo comando sem a opção. Você pode agendá-lo pela política de execução da aplicação:

```bash
php spark auditlog:prune
```

O comando e o método abaixo são explícitos e nunca são executados automaticamente. Também é possível chamar o serviço diretamente:

```php
$deletedRows = service('auditLog')->pruneExpired();
```

O comando e os métodos usam `retentionDays` e `searchDatabaseGroup`; `countExpired()` e `pruneExpired()` também aceitam uma conexão como primeiro argumento. Com `retentionDays = 0`, o comando informa o erro e termina sem apagar dados; os métodos lançam `LogicException`.

Para executar a limpeza automaticamente, configure `retentionDays` com um valor positivo e agende o comando diariamente no cron do servidor. Exemplo para executar às 2h:

```cron
0 2 * * * cd /var/www/minha-aplicacao && /usr/bin/php spark auditlog:prune >> writable/logs/auditlog-prune.log 2>&1
```

Substitua o diretório da aplicação e o caminho do PHP pelos valores do servidor. O comando é idempotente: cada execução remove somente os eventos anteriores ao período configurado. Faça primeiro um teste manual com `php spark auditlog:prune --dry-run`.

## Contexto da requisição

Por padrão, nenhum dado da requisição HTTP é acrescentado ao contexto. Para registrar metadados, configure explicitamente os campos desejados em `app/Config/AuditLog.php`:

```php
$this->requestContextFields = ['ip_address', 'user_agent', 'request_id'];
```

Os valores são armazenados em `context.request_metadata`. O IP vem de `IncomingRequest::getIPAddress()` e respeita `Config\App::$proxyIPs`; configure somente proxies confiáveis. User-agents acima de 512 bytes são omitidos. O ID é lido do cabeçalho `X-Request-ID` e só é registrado se contiver de 1 a 128 caracteres ASCII alfanuméricos, ponto, sublinhado, dois-pontos ou hífen. Esses campos não são capturados em comandos CLI. Considere as obrigações de privacidade e retenção antes de habilitá-los.

## Dashboard administrativo

O dashboard é opcional, somente de leitura e não registra rotas automaticamente. Para acessá-lo, habilite-o na configuração, registre as rotas da aplicação e proteja-as com autenticação e autorização.

O pacote fornece os valores padrão em `src/Config/AuditLog.php`, e `dashboardEnabled` é `false`. O Composer não cria `app/Config/AuditLog.php` na aplicação: essa configuração pertence ao projeto que instala o pacote. Se quiser manter o dashboard desativado, não precisa criar nenhum arquivo nem registrar suas rotas.

### 1. Habilite o dashboard

Para habilitar, crie `app/Config/AuditLog.php` na aplicação, estenda a configuração base do pacote e defina a autorização. Este exemplo usa CodeIgniter Shield e permite somente usuários autenticados do grupo `admin`:

```php
<?php

namespace Config;

use AuditLog\Config\AuditLog as BaseAuditLog;

class AuditLog extends BaseAuditLog
{
    public function __construct()
    {
        parent::__construct();

        $this->dashboardEnabled = true;
        $this->dashboardRoutePrefix = 'admin/auditlog';
        $this->dashboardAuthorizer = static fn (): bool =>
            auth()->loggedIn() && (auth()->user()?->inGroup('admin') ?? false);
    }
}
```

O callback `dashboardAuthorizer` é obrigatório para liberar o acesso. Sem ele, ou se retornar `false`, o dashboard responde `403 Forbidden`. Se `dashboardEnabled` estiver `false`, responde `404 Not Found`.

Se a resposta exibida for literalmente `Not found.`, o controller foi alcançado, mas `dashboardEnabled` está desativado na configuração carregada pela aplicação. Confirme se `app/Config/AuditLog.php` estende `AuditLog\Config\AuditLog` e define `$this->dashboardEnabled = true`. Se aparecer a página 404 padrão do CodeIgniter, confira se as rotas abaixo foram registradas.

### 2. Registre e proteja as rotas

Em `app/Config/Routes.php`, registre as rotas com o prefixo configurado. Se alterar `$dashboardRoutePrefix`, use o mesmo valor neste grupo. Com Shield, use o filtro `session` para exigir uma sessão autenticada; o callback acima também verifica o grupo `admin`:

```php
$dashboardPath = trim(config('AuditLog')->dashboardRoutePrefix, '/');

$routes->group($dashboardPath, [
    'namespace' => 'AuditLog\Dashboard\Controllers',
    'filter'    => 'session',
], static function ($routes): void {
    $routes->get('/', 'DashboardController::index');
    $routes->get('export/csv', 'DashboardController::exportCsv');
    $routes->get('export/json', 'DashboardController::exportJson');
    $routes->get('(:num)', 'DashboardController::show/$1');
});
```

Sem Shield, substitua `session` pelo alias de filtro de autenticação/autorização configurado pela aplicação e adapte o callback para sua solução de acesso.

### 3. Acesse

Com a aplicação em execução, abra **`https://seu-dominio/admin/auditlog`** usando o prefixo padrão. Se configurou outro prefixo, acesse esse caminho. A lista exibe eventos paginados e permite filtrar por ação, tabela, ID do registro, ator, nível de acesso e período.

Os links **Exportar CSV** e **Exportar JSON** exportam todos os registros correspondentes aos filtros ativos, independentemente da página exibida. Ambas as rotas exigem a mesma autorização do dashboard. Para evitar downloads excessivos, cada formato respeita `dashboardExportMaxRows`; se o total filtrado ultrapassar esse valor, o endpoint responde `413` e solicita filtros mais específicos. Campos aninhados são serializados como JSON nas células CSV, e valores que poderiam ser interpretados como fórmulas por planilhas recebem escape preventivo.

Clique na ação para abrir os detalhes do evento. A tela compara os snapshots campo a campo e identifica valores adicionados, removidos ou alterados; arrays e objetos são apresentados como JSON. Os snapshots já estão sanitizados, e leituras não incluem snapshots dos valores consultados. As páginas são somente de leitura e as respostas incluem `Cache-Control: no-store`. Proteja o acesso à rede e configure uma política de autorização adequada para os dados exibidos.

A paginação aceita de 1 a 100 registros por página.

Para consumir a busca paginada sem a interface:

```php
$results = service('auditLog')->searchPage([
    'action' => 'update',
    'from'   => '2026-01-01',
    'to'     => '2026-01-31',
], page: 1, perPage: 25);
```

O intervalo usa datas inclusivas no formato `YYYY-MM-DD`. Filtros de período inválidos e limites de paginação fora da faixa permitida são rejeitados.

## Habilitar auditoria em um modelo

Com o pacote e a descoberta de registrars do CI4 habilitados (padrão), `php spark make:model ProductModel` gera o model estendendo `AuditLog\AuditModel`. As opções nativas `--table`, `--dbgroup` e `--return` continuam disponíveis. Configure os campos permitidos normalmente:

```php
<?php

namespace App\Models;

use AuditLog\AuditModel;

class ProductModel extends AuditModel
{
    protected $table         = 'products';
    protected $primaryKey    = 'id';
    protected $allowedFields = ['name', 'price'];
}
```

Essa configuração é aplicada a novos models gerados enquanto o AuditLog estiver instalado. Models existentes não são alterados; faça-os estender `AuditLog\AuditModel` ou usar `AuditLog\AuditableModel`. Para manter templates próprios da aplicação, defina `$this->overrideModelGenerators = false` em `app/Config/AuditLog.php`.

## Integrar com CodeIgniter Shield e outros modelos de plugins

O comando `php spark shield:model UserModel` gera um model que já estende `ShieldUserModel`. PHP não permite herdar também de `AuditModel`. Com a descoberta de pacotes/registrars do CI4 habilitada (padrão), o AuditLog troca o template desse comando para incluir `AuditLog\AuditableModel` automaticamente:

```php
<?php

namespace App\Models;

use AuditLog\AuditableModel;
use AuditLog\AuditableModelInterface;
use AuditLog\Integrations\Shield\AuditableUser;
use CodeIgniter\Shield\Models\UserModel as ShieldUserModel;

class UserModel extends ShieldUserModel implements AuditableModelInterface
{
    use AuditableModel;

    protected $returnType = AuditableUser::class;

    protected function initialize(): void
    {
        parent::initialize();

        $this->allowedFields = [
            ...$this->allowedFields,
            'first_name',
        ];
    }
}
```

O trait envolve o construtor herdado, preserva os callbacks existentes do Shield e acrescenta os callbacks de auditoria. Não é necessário alterar arquivos do vendor nem adicionar chamadas de auditoria a cada CRUD. Models Shield já gerados antes da instalação do AuditLog precisam receber `use AuditLog\AuditableModel;` manualmente. Para auditar também alterações de grupos e permissões, defina `protected $returnType = AuditLog\Integrations\Shield\AuditableUser::class;` nesses models. Se o model da aplicação definir seu próprio `__construct()`, chame `parent::__construct(...)` e, em seguida, `$this->initializeAuditLog()`.

O mesmo trait pode ser usado em qualquer model de plugin que estenda `CodeIgniter\Model`, mantendo a herança original. Para permitir também a reversão, implemente `AuditLog\AuditableModelInterface`; o trait já fornece os métodos exigidos por essa interface. Isso inclui outros models do Shield, desde que a aplicação configure e use esses models personalizados. O registro cobre somente a tabela daquele model; dados gravados por outros models continuam precisando da mesma integração.

### Auditar eventos de autenticação e autorização do Shield

O Shield continua sendo uma dependência opcional; instale `codeigniter4/shield` na aplicação para usar esta integração. O pacote descobre automaticamente seus listeners quando a descoberta de eventos em pacotes Composer está habilitada (`Config\Modules::$discoverInComposer`, padrão do CodeIgniter 4). Ative somente os eventos que deseja auditar em `app/Config/AuditLog.php`:

```php
$this->shieldAuditEvents = [
    'login',
    'logout',
    'failedLogin',
    'register',
    'groupChanges',
    'permissionChanges',
];
```

`login`, `logout`, `failedLogin` e `register` são eventos emitidos pelo Shield. Eles são registrados como `shield.login`, `shield.logout`, `shield.failed_login` e `shield.register`, usando a tabela e o nome de tabela de usuários configurados no Shield. Falhas de login guardam somente os campos `email`, `username` e `identifier` presentes no evento; senha e outros campos de credenciais não são armazenados.

As operações CRUD da linha do usuário continuam sendo registradas pelo trait `AuditableModel`; `shieldAuditEvents` não substitui essa integração. Se o model também auditar CRUD, um cadastro pode gerar tanto a ação `create` quanto `shield.register`.

`groupChanges` e `permissionChanges` registram snapshots anteriores e novos para chamadas `addGroup()`, `removeGroup()`, `syncGroups()`, `addPermission()`, `removePermission()` e `syncPermissions()` na entidade `AuditableUser`. O template `php spark shield:model` já configura essa entidade. Para models existentes, ajuste o `returnType` como mostrado acima. As ações ficam identificadas como `shield.group_changes` e `shield.permission_changes`.

As ações selecionadas em `shieldAuditEvents` são habilitadas automaticamente, sem adicioná-las também a `enabledActions`. As alterações de associação a grupos e permissões e seus logs são confirmados na mesma transação. Por isso, a tabela de auditoria deve estar acessível pelo mesmo grupo de banco definido em `config('Auth')->DBGroup` para essa integração.

### Integrar com CodeIgniter Settings

O handler opcional `AuditLog\Integrations\Settings\DatabaseHandler` audita `set()`, `setMany()`, `forget()` e `forgetMany()` do handler de banco do Settings. O pacote Settings precisa estar instalado; o AuditLog não o adiciona como dependência obrigatória.

Configure o handler na classe `app/Config/Settings.php`:

```php
<?php

namespace Config;

use AuditLog\Integrations\Settings\DatabaseHandler as AuditLogSettingsHandler;
use CodeIgniter\Settings\Config\Settings as BaseSettings;

class Settings extends BaseSettings
{
    public $database = [
        'class'       => AuditLogSettingsHandler::class,
        'table'       => 'settings',
        'group'       => 'default',
        'writeable'   => true,
        'deferWrites' => false,
    ];
}
```

Inclua `settings.set` e `settings.forget` em `enabledActions`. A tabela Settings e a tabela de auditoria devem usar o mesmo grupo de banco e uma engine transacional. `deferWrites` precisa permanecer desabilitado para que a alteração e o log sejam confirmados juntos. A operação `flush()` é recusada pelo handler auditado; use `forgetMany()` para remoções explícitas e registráveis. As ações personalizadas do Settings guardam valores anteriores e novos, mas não são revertidas automaticamente por `revert()`.

Outros componentes que gravam diretamente por Query Builder continuam sem interceptação automática; use `recordCustomAction()` ou um adaptador específico para eles.

As operações padrão ficam instrumentadas sem chamadas extras:

```php
use App\Models\ProductModel;

$products = model(ProductModel::class);

// CREATE: retorna o ID inserido por padrão.
$id = $products->insert([
    'name'  => 'Teclado',
    'price' => 199.90,
]);

// READ: registra os IDs retornados.
$product = $products->find($id);

// UPDATE: registra old_values e new_values.
$products->update($id, ['price' => 179.90]);

// DELETE: registra os valores anteriores.
$products->delete($id);
```

O log guarda os dados do registro, exceto os nomes de campos listados em `excludedFields` e `excludedFieldsByTable`. `allowedFieldsByTable`, quando configurado, limita os campos de primeiro nível registrados para cada tabela. Campos omitidos não podem ser restaurados; não remova campos sensíveis da lista apenas para tornar uma reversão possível.

### O que é interceptado

- Escritas `insert()`, `update($id, ...)` e `delete($id)` do modelo.
- Leituras `find()`, `findAll()` e `first()`. O log armazena os IDs retornados, não o conteúdo lido; consultas sem resultados não geram evento de leitura.
- Escritas e respectivos eventos de auditoria são executados na mesma transação. Se o log não puder ser salvo, a escrita é revertida.
- O modelo precisa manter os callbacks habilitados, que é o padrão do CI4.

## Ações personalizadas

Inclua o nome da ação em `enabledActions` e registre-a no ponto da aplicação em que ocorrer:

```php
$products->auditAction(
    'export',
    null,
    [],
    ['format' => 'csv', 'rows' => 25],
);
```

A assinatura é `auditAction($action, $recordId, $newValues, $context)`. Por exemplo, uma ação de aprovação pode registrar o registro afetado e o contexto:

```php
$products->auditAction(
    'approve',
    $id,
    ['status' => 'approved'],
    ['reason' => 'Aprovado pelo supervisor'],
);
```

O pacote não consegue inferir ações específicas do negócio: o código da aplicação deve chamar `auditAction()` explicitamente. Ações personalizadas não são revertidas automaticamente.

Para registrar valores anteriores em uma ação personalizada sem usar `auditAction()`, passe-os como último argumento opcional de `recordCustomAction()`.

## Consultar o histórico

`search()` devolve os registros mais recentes primeiro e aceita os filtros `action`, `table_name`, `record_id`, `actor_id` e `access_level`. O limite padrão é 100 e o máximo é 500:

```php
$entries = service('auditLog')->search([
    'table_name'   => 'products',
    'record_id'    => (string) $id,
    'access_level' => 'admin',
], 50);

foreach ($entries as $entry) {
    echo $entry['action'];
    $before = $entry['old_values']; // array decodificado
    $after  = $entry['new_values'];
}
```

O pacote não cria páginas ou rotas administrativas. Restrinja a consulta do histórico a usuários autorizados pela aplicação; os logs podem conter dados pessoais ou comerciais.

## Reverter uma operação

`revert()` aceita o ID de um evento `create`, `update` ou `delete` e uma instância do model correspondente. Models que estendem `AuditModel` já implementam o contrato; models com o trait devem implementar `AuditableModelInterface`:

```php
$reversalId = service('auditLog')->revert(
    $auditId,
    model(ProductModel::class),
);
```

- Reverter `create` remove fisicamente o registro criado.
- Reverter `update` restaura os valores anteriores.
- Reverter `delete` restaura a linha excluída ou desfaz o soft delete.
- A reversão e o novo evento `revert` são gravados em uma transação.
- A mesma entrada não pode ser revertida duas vezes. A operação também é recusada se os valores registrados já mudaram.

`revert()` não autentica nem autoriza quem a chama. Valide as permissões no controller/rota antes de permitir uma reversão. Escolha explicitamente o evento correto no histórico: reverter um evento antigo pode falhar se a linha tiver sido alterada depois dele.

## Limites e cuidados

- Somente modelos que estendem `AuditLog\AuditModel` ou usam `AuditLog\AuditableModel` são auditados.
- Para reverter operações de um model que usa o trait, a classe também deve implementar `AuditLog\AuditableModelInterface`.
- Escritas/leitura feitas diretamente por Query Builder ou SQL não são interceptadas.
- `insertBatch()`, `updateBatch()`, `replace()` e atualizações/exclusões sem IDs explícitos são rejeitadas quando a ação correspondente está habilitada, pois não permitem snapshots seguros.
- A busca e a limpeza usam `searchDatabaseGroup` ou a conexão explícita passada ao serviço; a reversão usa a conexão configurada no modelo.
- Alterações, exclusões e reversões usam bloqueio explícito de linha em MySQLi, Postgre, OCI8 e SQLSRV. SQLite3 depende do bloqueio de escrita transacional da engine.
- Para rollback consistente, as tabelas de negócio e de auditoria precisam usar uma engine transacional e a mesma conexão.
- Campos excluídos não entram em snapshots, verificações de conflito ou reversões. Restrições de chave estrangeira e efeitos em cascata podem exigir tratamento específico da aplicação.
- A limpeza por retenção remove entradas antigas e, portanto, também remove o histórico de reversão dessas entradas.
- Defina autorização e proteção de acesso aos logs conforme a política do sistema.

## Desenvolvimento e testes

```bash
composer test
```

O comando executa a suíte sem coleta de cobertura; os testes de banco requerem a extensão PHP `sqlite3`. Para gerar relatórios de cobertura, instale e habilite um driver compatível, como Xdebug ou PCOV, e execute:

```bash
composer test:coverage
```

Sem um driver de cobertura, o PHPUnit emite um aviso que, pela configuração estrita da suíte, faz o comando de cobertura terminar com erro.
