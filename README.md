# CodeIgniter 4 AuditLog

Pacote para registrar auditoria de operações de modelos em aplicações CodeIgniter 4. Armazena o ator e seu nível de acesso, registra ações CRUD e ações personalizadas, mantém snapshots dos valores e permite reverter alterações compatíveis.

## Recursos

- Auditoria automática de `insert()`, `update()` e `delete()` em modelos que estendem `AuditLog\AuditModel`.
- Auditoria de leituras por `find()`, `findAll()` e `first()`, armazenando os IDs consultados, sem copiar os valores lidos.
- Snapshots anteriores e posteriores a alterações.
- Resolvedor configurável para identidade, grupos e nível de acesso, sem dependência obrigatória de Shield.
- Ações personalizadas e busca por ação, tabela, registro, ator e nível de acesso.
- Reversão transacional de operações `create`, `update` e `delete`, com proteção contra sobrescrever dados alterados depois.
- Exclusão de campos sensíveis dos snapshots por padrão.

## Requisitos

- PHP 8.2 ou superior.
- CodeIgniter 4.7 ou superior.
- Banco configurado no projeto. Para rollback conjunto, as tabelas envolvidas devem usar engine transacional e a mesma conexão.

## Publicar no GitHub e disponibilizar pelo Composer

### 1. Configure o nome do pacote

O nome declarado atualmente em `composer.json` é `areski/ci4-auditlog`. O nome Composer tem o formato `vendor/pacote` e deve ser o nome que você pretende publicar no Packagist. Se sua conta GitHub/Packagist for outra, altere também os campos `name` e `homepage` de `composer.json` antes de publicar.

Por exemplo, para a conta `SEU_USUARIO`:

```json
{
    "name": "SEU_USUARIO/ci4-auditlog",
    "homepage": "https://github.com/SEU_USUARIO/ci4-auditlog"
}
```

### 2. Crie o repositório no GitHub

Crie no GitHub um repositório chamado `ci4-auditlog`. No diretório do pacote, inicialize o Git (se ainda não estiver inicializado), faça o primeiro commit e envie:

```bash
git init -b main
git add .
git commit -m "Initial CodeIgniter audit log package"
git remote add origin https://github.com/SEU_USUARIO/ci4-auditlog.git
git push -u origin main
```

Substitua `SEU_USUARIO` pela conta real. Se o repositório já tiver commits, não execute novamente `git init`; configure o remoto e envie a branch existente.

### 3. Registre o pacote no Packagist

Um repositório GitHub, sozinho, não torna automaticamente o pacote disponível com `composer require`. Para a instalação mais simples:

1. Entre em [packagist.org](https://packagist.org/) e conecte sua conta GitHub.
2. Use **Submit** e informe a URL do repositório, por exemplo `https://github.com/SEU_USUARIO/ci4-auditlog`.
3. Configure a integração ou o webhook do Packagist para atualizar a versão quando houver novos pushes e tags.
4. Confirme que o nome exibido no Packagist é o mesmo campo `name` de `composer.json`.

Publique versões estáveis usando tags SemVer. Por exemplo:

```bash
git tag v1.0.0
git push origin v1.0.0
```

Depois, um projeto poderá instalar a versão estável com:

```bash
composer require SEU_USUARIO/ci4-auditlog:^1.0
```

### Instalar direto do GitHub, sem Packagist

Também é possível declarar o repositório Git VCS no `composer.json` da aplicação:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/SEU_USUARIO/ci4-auditlog"
        }
    ],
    "require": {
        "SEU_USUARIO/ci4-auditlog": "^1.0"
    }
}
```

Essa opção funciona melhor com tags. Para testar uma branch ainda sem versão estável, use uma dependência como `"dev-main@dev"` e troque temporariamente a constraint por essa versão. Não é recomendado depender permanentemente de uma branch de desenvolvimento.

## Instalação em um projeto CodeIgniter 4

Com o pacote publicado no Packagist:

```bash
composer require areski/ci4-auditlog
php spark migrate --all
```

Use no comando Composer o nome efetivamente publicado, especialmente se você alterou o `vendor` no passo anterior. `migrate --all` executa as migrações da aplicação e dos pacotes descobertos pelo CI4. A descoberta de pacotes Composer deve estar habilitada em `Config\Modules` (`discoverInComposer = true`, padrão do CI4).

Configure primeiro o banco da aplicação. Se o projeto usa um grupo de banco diferente para os modelos auditados, execute a migração nesse grupo também. A busca do pacote usa a conexão padrão; a reversão usa a conexão do modelo.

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
| `enabledActions` | `create`, `read`, `update`, `delete`, `revert` | Ações que serão registradas. Inclua aqui cada ação personalizada. |
| `ignoredTables` | `audit_logs` | Tabelas que não devem ser auditadas. |
| `excludedFields` | Campos de senha, token, chave e segredo | Campos omitidos recursivamente dos snapshots. |
| `actorResolver` | `null` | Closure que fornece ID, nível de acesso e grupos do ator atual. |

## Habilitar auditoria em um modelo

Estenda `AuditLog\AuditModel` e configure a tabela, chave primária e campos permitidos normalmente:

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

O log guarda os dados do registro, exceto os nomes de campos listados em `excludedFields`. Campos omitidos não podem ser restaurados. Não remova campos sensíveis da lista apenas para tornar uma reversão possível.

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

`revert()` aceita o ID de um evento `create`, `update` ou `delete` e uma instância do `AuditModel` correspondente:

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

- Somente modelos que estendem `AuditLog\AuditModel` são auditados.
- Escritas/leitura feitas diretamente por Query Builder ou SQL não são interceptadas.
- `insertBatch()`, `updateBatch()`, `replace()` e atualizações/exclusões sem IDs explícitos são rejeitadas quando a ação correspondente está habilitada, pois não permitem snapshots seguros.
- A busca usa a conexão padrão. A reversão usa a conexão configurada no modelo.
- Para rollback consistente, as tabelas de negócio e de auditoria precisam usar uma engine transacional e a mesma conexão.
- Campos excluídos não entram em snapshots, verificações de conflito ou reversões. Restrições de chave estrangeira e efeitos em cascata podem exigir tratamento específico da aplicação.
- Defina autorização, retenção e proteção de acesso aos logs conforme a política do sistema.

## Desenvolvimento e testes

```bash
composer test
```
