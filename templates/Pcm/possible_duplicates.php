<?php
$this->assign('title', 'Possíveis O.S. Duplicadas');
$route = ['_name' => 'pcm-possible-duplicates'];
$current = $route + ['?' => $filters + ['tab' => $tab]];
$orderLink = fn(string $number, string $branch) => $this->Html->link($number, [
    '_name' => 'pcm-protheus-order', 'number' => $number, '?' => ['filial' => $branch],
], ['target' => '_blank', 'rel' => 'noopener', 'title' => 'Abrir detalhes em nova aba']);
$localTime = fn(string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i');
?>
<h1>Possíveis O.S. Duplicadas</h1>
<p>Compare as O.S. abertas do mesmo Bem na mesma filial. O PCM avalia cada par e realiza eventuais encerramentos ou cancelamentos manualmente no TOTVS.</p>
<?php if (!$enabled): ?><p class="alert alert-info">Para registrar e desfazer análises, configure o banco local do PCM em PostgreSQL.</p><?php endif; ?>
<nav class="nav nav-tabs mb-3" aria-label="Análises de duplicidade">
    <?php foreach (['pending' => 'Pendências', 'confirmed' => 'Confirmadas em aberto', 'history' => 'Histórico de análises'] as $key => $label): ?>
        <?= $this->Html->link($key === 'confirmed' && $tab !== 'history' && !$error ? "$label ($confirmedCount)" : $label,
            $route + ['?' => array_replace($filters, ['page' => 1, 'tab' => $key])],
            ['class' => 'nav-link' . ($tab === $key ? ' active' : ''), 'aria-current' => $tab === $key ? 'page' : null]) ?>
    <?php endforeach; ?>
</nav>
<?php if ($tab !== 'history'): ?>
<?= $this->Form->create(null, ['type' => 'get', 'url' => $route, 'class' => 'd-flex flex-wrap align-items-end gap-3 mb-3']) ?>
<?= $this->Form->hidden('tab', ['value' => $tab]) ?>
<?php foreach (['asset' => 'Equipamento (código ou nome)', 'number' => 'Número da O.S.', 'cost_center' => 'Centro de custo'] as $field => $label): ?>
    <?= $this->Form->control($field, ['type' => 'text', 'label' => $label, 'class' => 'form-control', 'maxlength' => 100, 'value' => $filters[$field]]) ?>
<?php endforeach; ?>
<?= $this->Form->control('level', ['label' => 'Semelhança', 'class' => 'form-select', 'options' => ['' => 'Todas', 'alta' => 'Alta', 'media' => 'Média'], 'value' => $filters['level']]) ?>
<?= $this->Form->button('Filtrar', ['class' => 'btn btn-primary']) ?>
<?= $this->Html->link('Limpar filtros', $route + ['?' => ['tab' => $tab]]) ?>
<?= $this->Form->end() ?>
<details class="mb-4"><summary>Como a semelhança é calculada?</summary>
    <p>A comparação usa a descrição de cada O.S. e, quando ela está vazia, o nome do serviço. Palavras relevantes em comum pesam 55% e sequências de dois caracteres em comum pesam 45%. Acentos, pontuação e diferenças de caixa são ignorados.</p>
    <p>“Troca” e “trocar” contam como a mesma ação. A lista mostra pares com pelo menos uma palavra relevante em comum. Semelhança alta começa em 85% e média em 65%.</p>
</details>
<?php endif; ?>
<?php if ($error): ?>
    <p class="alert alert-warning" role="alert"><?= h($error) ?></p>
<?php elseif ($tab === 'pending' && !$result['groups']): ?>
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
                        <th scope="row"><?= $orderLink($order['number'], $order['branch']) ?></th>
                        <td><?= h($order['description'] ?: '—') ?></td>
                        <td><?= h(trim($order['service_code'] . ' ' . $order['service_name']) ?: '—') ?></td>
                        <td><?= h($order['cost_center'] ?: '—') ?></td><td><?= h($order['area'] ?: '—') ?></td>
                        <td>Aberta (<?= h($order['situation']) ?>)</td><td><?= h($order['origin_date'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>
            <?php if ($enabled): ?>
                <?= $this->Form->create(null, ['url' => $current, 'class' => 'd-flex flex-wrap gap-2 mb-3']) ?>
                <?= $this->Form->hidden('branch', ['value' => $group['asset']['branch']]) ?>
                <?= $this->Form->hidden('first_number', ['value' => $pair['orders'][0]['number']]) ?>
                <?= $this->Form->hidden('second_number', ['value' => $pair['orders'][1]['number']]) ?>
                <?= $this->Form->button('Não são duplicadas', ['name' => 'decision', 'value' => 'dismissed', 'class' => 'btn btn-outline-secondary']) ?>
                <?= $this->Form->button('Confirmar duplicidade', ['name' => 'decision', 'value' => 'confirmed', 'class' => 'btn btn-primary']) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>
<?php if (!$error && $tab !== 'pending'): ?>
    <?php if (!$items): ?>
        <p><?= $tab === 'history' ? 'Nenhuma análise nesta página.' : 'Nenhuma duplicidade confirmada em aberto nesta página.' ?></p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th>Filial</th><th>O.S.</th><th>O.S.</th><th>Decisão</th>
                <?php if ($tab === 'history'): ?><th>Registrada por</th><th>Revisão</th><?php else: ?><th>Equipamento</th><?php endif; ?>
            </tr></thead><tbody>
            <?php foreach ($items as $item): ?>
                <tr><td><?= h($item['branch']) ?></td>
                    <td><?= $orderLink($item['first_number'], $item['branch']) ?></td>
                    <td><?= $orderLink($item['second_number'], $item['branch']) ?></td>
                    <td><?= $item['decision'] === 'confirmed' ? 'Duplicidade confirmada' : 'Não são duplicadas' ?></td>
                    <?php if ($tab === 'history'): ?>
                        <td><?= h($item['author']) ?> · <?= h($localTime($item['created'])) ?></td>
                        <td><?php if ($item['undone_at']): ?>
                            Desfeita por <?= h($item['undo_author']) ?> · <?= h($localTime($item['undone_at'])) ?>
                        <?php else: ?>
                            <?= $this->Form->postLink('Desfazer decisão', $current, ['data' => ['decision' => 'undo', 'id' => $item['id']],
                                'confirm' => 'Desfazer a decisão deste par?', 'class' => 'btn btn-outline-secondary btn-sm']) ?>
                        <?php endif; ?></td>
                    <?php else: ?>
                        <td><?= h($item['orders'][0]['asset_code'] . ' ' . $item['orders'][0]['asset_name']) ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
    <?php endif; ?>
<?php endif; ?>
<?php if (!$error && ($filters['page'] > 1 || $more)): ?>
    <nav aria-label="Paginação das comparações">
        <?php if ($filters['page'] > 1): ?>
            <?= $this->Html->link('Anterior', $route + ['?' => array_replace($filters, ['page' => $filters['page'] - 1, 'tab' => $tab])]) ?>
        <?php endif; ?>
        Página <?= $filters['page'] ?>
        <?php if ($more): ?>
            <?= $this->Html->link('Próxima', $route + ['?' => array_replace($filters, ['page' => $filters['page'] + 1, 'tab' => $tab])]) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
