<?php
$this->assign('title', 'Possíveis O.S. Duplicadas');
$route = ['_name' => 'pcm-possible-duplicates'];
?>
<h1>Possíveis O.S. Duplicadas</h1>
<p>Compare as O.S. abertas do mesmo Bem na mesma filial. O PCM avalia cada par e realiza eventuais encerramentos ou cancelamentos manualmente no TOTVS.</p>
<?= $this->Form->create(null, ['type' => 'get', 'url' => $route, 'class' => 'd-flex flex-wrap align-items-end gap-3 mb-3']) ?>
<?php foreach (['asset' => 'Equipamento (código ou nome)', 'number' => 'Número da O.S.', 'cost_center' => 'Centro de custo'] as $field => $label): ?>
    <?= $this->Form->control($field, ['type' => 'text', 'label' => $label, 'class' => 'form-control', 'maxlength' => 100, 'value' => $filters[$field]]) ?>
<?php endforeach; ?>
<?= $this->Form->control('level', ['label' => 'Semelhança', 'class' => 'form-select', 'options' => ['' => 'Todas', 'alta' => 'Alta', 'media' => 'Média'], 'value' => $filters['level']]) ?>
<?= $this->Form->button('Filtrar', ['class' => 'btn btn-primary']) ?>
<?= $this->Html->link('Limpar filtros', $route) ?>
<?= $this->Form->end() ?>
<details class="mb-4"><summary>Como a semelhança é calculada?</summary>
    <p>A comparação usa a descrição de cada O.S. e, quando ela está vazia, o nome do serviço. Palavras relevantes em comum pesam 55% e sequências de dois caracteres em comum pesam 45%. Acentos, pontuação e diferenças de caixa são ignorados.</p>
    <p>“Troca” e “trocar” contam como a mesma ação. A lista mostra pares com pelo menos uma palavra relevante em comum. Semelhança alta começa em 85% e média em 65%.</p>
</details>
<?php if ($error): ?>
    <p class="alert alert-warning" role="alert"><?= h($error) ?></p>
<?php elseif (!$result['groups']): ?>
    <p>Nenhuma possível duplicidade encontrada nesta página com os filtros selecionados.</p>
<?php endif; ?>
<?php foreach ($result['groups'] ?? [] as $group): ?>
    <section class="card p-3 mb-4">
        <h2><?= h($group['asset']['asset_code']) ?> <?= h($group['asset']['asset_name']) ?></h2>
        <p>Filial <?= h($group['asset']['branch'] ?: 'compartilhada') ?></p>
        <?php foreach ($group['pairs'] as $pair): ?>
            <h3>Possível duplicidade · <?= $pair['score'] ?>% (<?= $pair['level'] === 'alta' ? 'Alta' : 'Média' ?>)</h3>
            <p>Palavras em comum: <?= h(implode(', ', $pair['words'])) ?></p>
            <div class="table-responsive" tabindex="0" role="region" aria-label="Comparação das duas ordens">
                <table class="table align-middle"><thead><tr>
                    <th>O.S.</th><th>Descrição</th><th>Serviço</th><th>Centro de custo</th><th>Área</th><th>Situação</th><th>Abertura</th>
                </tr></thead><tbody>
                <?php foreach ($pair['orders'] as $order): ?>
                    <tr>
                        <th scope="row"><?= h($order['number']) ?></th>
                        <td><?= h($order['description'] ?: '—') ?></td>
                        <td><?= h(trim($order['service_code'] . ' ' . $order['service_name']) ?: '—') ?></td>
                        <td><?= h($order['cost_center'] ?: '—') ?></td><td><?= h($order['area'] ?: '—') ?></td>
                        <td>Aberta (<?= h($order['situation']) ?>)</td><td><?= h($order['origin_date'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>
<?php if (!$error && ($filters['page'] > 1 || $result['more'])): ?>
    <nav aria-label="Paginação das comparações">
        <?php if ($filters['page'] > 1): ?>
            <?= $this->Html->link('Anterior', $route + ['?' => array_replace($filters, ['page' => $filters['page'] - 1])]) ?>
        <?php endif; ?>
        Página <?= $filters['page'] ?>
        <?php if ($result['more']): ?>
            <?= $this->Html->link('Próxima', $route + ['?' => array_replace($filters, ['page' => $filters['page'] + 1])]) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
