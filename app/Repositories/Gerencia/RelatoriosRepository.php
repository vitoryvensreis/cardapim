<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Gerencia;

use Cardapim\Services\Gerencia\FiltrosRelatorios;
use PDO;

/** Relatório gerencial somente leitura. Todas as relações respeitam id_restaurante. */
final class RelatoriosRepository
{
    public function __construct(private readonly PDO $db, private readonly int $idRestaurante) {}

    private function base(FiltrosRelatorios $f, bool $porPedido=false): array
    {
        $v=$f->f;
        $data=$v['data_por']==='fechamento' ? 'p.concluido_em' : 'i.criado_em';
        $situacao="CASE WHEN i.cancelado_em IS NOT NULL OR p.status='cancelado' THEN 'cancelado'
                    WHEN p.status='concluido' THEN 'vendido' ELSE 'aberto' END";
        $sql=" FROM pedido_itens i JOIN pedidos p ON p.id=i.id_pedido AND p.id_restaurante=i.id_restaurante
            LEFT JOIN produtos pr ON pr.id=i.id_produto AND pr.id_restaurante=i.id_restaurante
            LEFT JOIN mesas m ON m.id=p.id_mesa AND m.id_restaurante=p.id_restaurante
            LEFT JOIN " . chr(96) . "user" . chr(96) . " u ON u.id=i.id_user AND u.id_restaurante=i.id_restaurante
            WHERE i.id_restaurante=? AND $data>=? AND $data<?";
        if ($porPedido) {
            // Uma comanda ainda vazia também pertence ao histórico do seu período.
            $data=$v['data_por']==='fechamento' ? 'p.concluido_em' : 'COALESCE(i.criado_em,p.criado_em)';
            $sql=" FROM pedidos p LEFT JOIN pedido_itens i ON i.id_pedido=p.id AND i.id_restaurante=p.id_restaurante
                LEFT JOIN produtos pr ON pr.id=i.id_produto AND pr.id_restaurante=p.id_restaurante
                LEFT JOIN mesas m ON m.id=p.id_mesa AND m.id_restaurante=p.id_restaurante
                WHERE p.id_restaurante=? AND $data>=? AND $data<?";
        }
        $params=[$this->idRestaurante,$f->periodo->inicio(),$f->periodo->fimExclusivo()];
        if ($v['situacao']!=='todos') {
            // No drill-down de um produto, preserva a situação histórica do item.
            if ($porPedido && $v['nome_historico']==='') {
                $sql .= match($v['situacao']) {
                    'vendido'=>" AND p.status='concluido'",
                    'cancelado'=>" AND p.status='cancelado'",
                    default=>" AND p.status NOT IN ('concluido','cancelado')",
                };
            } else {
                $sql .= match($v['situacao']) {
                    'vendido'=>" AND p.status='concluido' AND i.cancelado_em IS NULL",
                    'cancelado'=>" AND (p.status='cancelado' OR i.cancelado_em IS NOT NULL)",
                    default=>" AND p.status NOT IN ('concluido','cancelado') AND i.cancelado_em IS NULL",
                };
            }
        }
        $like=static fn(string $s):string=>'%'.str_replace(['!','%','_'],['!!','!%','!_'],$s).'%';
        if ($porPedido) {
            if ($v['cliente']!=='') {
                $termo=ltrim($v['cliente'],'# ');
                $sql.=" AND (p.cliente_nome LIKE ? ESCAPE '!' OR p.comanda_nome LIKE ? ESCAPE '!'";
                $params[]=$like($v['cliente']);$params[]=$like($v['cliente']);
                if (preg_match('/\\A[0-9]{1,18}\\z/',$termo)===1) {
                    $sql.=' OR p.numero=?';$params[]=$termo;
                    if (\Cardapim\Shared\Esquema::tem($this->db,'numero_dia')) {
                        $sql.=' OR p.numero_dia=?';$params[]=$termo;
                    }
                }
                $sql.=')';
            }
            if ($v['forma']!=='') {
                $sql.=' AND (p.forma_pagamento=?';
                $params[]=$v['forma'];
                // Registros de pagamentos parciais/mistos de comandas.
                if ($v['forma']==='misto') {
                    $sql.=' OR (SELECT COUNT(DISTINCT pg.forma) FROM pedido_pagamentos pg WHERE pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante)>1';
                } elseif (in_array($v['forma'],['dinheiro','debito','credito','pix_online','pix'],true)) {
                    $sql.=' OR EXISTS (SELECT 1 FROM pedido_pagamentos pg WHERE pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante AND pg.forma=?';
                    $params[]=$v['forma'];
                    if ($v['forma']==='pix') $sql.=" AND (p.forma_pagamento IS NULL OR p.forma_pagamento IN ('misto','pix'))";
                    $sql.=')';
                }
                $sql.=')';
            }
        }
        // A seleção por ID é exata, inclusive quando o nome histórico mudou.
        if ($v['busca']!=='' && $v['produto']==='') {
            $sql.=" AND (i.nome LIKE ? ESCAPE '!' OR pr.nome LIKE ? ESCAPE '!')";
            $params[]=$like($v['busca']); $params[]=$like($v['busca']);
        }
        if ($v['nome_historico']!=='') { $sql.=' AND i.nome=?'; $params[]=$v['nome_historico']; }
        if ($v['unidade']!=='') { $sql.=' AND i.unidade=?'; $params[]=$v['unidade']; }
        foreach (['produto'=>'i.id_produto','categoria'=>'pr.id_categoria','pedido'=>'p.numero',
                  'mesa'=>'p.id_mesa','origem'=>'p.origem','funcionario'=>'i.id_user'] as $k=>$col) {
            if ($v[$k]==='') { continue; }
            if ($k==='pedido' && \Cardapim\Shared\Esquema::tem($this->db,'numero_dia')) {
                // Busca pelo numero do dia (o do cupom) ou pelo numero corrido.
                $sql.=' AND (p.numero=? OR p.numero_dia=?)'; $params[]=$v[$k]; $params[]=$v[$k];
                continue;
            }
            $sql.=" AND $col=?"; $params[]=$v[$k];
        }
        if ($v['comanda']!=='') {
            $sql.=" AND p.tipo IN ('mesa','balcao') AND (p.comanda_nome LIKE ? ESCAPE '!' OR p.cliente_nome LIKE ? ESCAPE '!'";
            $params[]=$like($v['comanda']);$params[]=$like($v['comanda']);
            if (preg_match('/\A[0-9]{1,18}\z/',$v['comanda'])===1) {
                $sql.=' OR p.numero=?';$params[]=$v['comanda'];
            }
            $sql.=')';
        }
        $ini=$v['hora_de'];$fim=$v['hora_ate'];
        if ($ini!=='' && $fim!=='') {
            $sql.=" AND (TIME($data)>=? ".($ini>$fim?'OR':'AND')." TIME($data)<=?)";
            $params[]=$ini.':00';$params[]=$fim.':59';
        } elseif ($ini!=='') {
            $sql.=" AND TIME($data)>=?";$params[]=$ini.':00';
        } elseif ($fim!=='') {
            $sql.=" AND TIME($data)<=?";$params[]=$fim.':59';
        }
        return [$sql,$params,$data,$situacao];
    }

    private function consultar(string $sql,array $params): array
    {
        $q=$this->db->prepare($sql);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resumo(FiltrosRelatorios $f): array
    {
        [$base,$params,,$situacao]=$this->base($f);
        return $this->consultar("SELECT $situacao AS situacao, i.unidade,
            SUM(i.quantidade) AS quantidade, SUM(i.total) AS total
            $base GROUP BY situacao,i.unidade ORDER BY situacao,i.unidade",$params);
    }

    public function linhas(FiltrosRelatorios $f,bool $exportar=false): array
    {
        if ($f->f['visao']==='pedido') { return $this->pedidos($f,$exportar); }
        [$base,$params,$data,$situacao]=$this->base($f);
        $agregado="i.unidade, $situacao AS situacao, SUM(i.quantidade) AS quantidade,
                     SUM(i.total) AS total, COUNT(DISTINCT p.id) AS pedidos";
        $sql=match($f->f['visao']) {
            'hora'=>"SELECT DATE_FORMAT($data,'%H:00') AS rotulo, $agregado $base
                      GROUP BY rotulo,i.unidade,situacao ORDER BY rotulo,situacao,i.unidade",
            'dia'=>"SELECT DATE($data) AS rotulo, $agregado $base
                     GROUP BY rotulo,i.unidade,situacao ORDER BY rotulo DESC,situacao,i.unidade",
            default=>"SELECT i.nome AS rotulo,i.id_produto AS produto_id,$agregado $base
                       GROUP BY i.id_produto,i.nome,i.unidade,situacao
                       ORDER BY quantidade DESC,rotulo,i.id_produto,i.unidade,situacao",
        };
        $limite=$exportar?FiltrosRelatorios::MAX_EXPORTAR:FiltrosRelatorios::POR_PAGINA;
        $offset=$exportar?0:($f->pagina-1)*$limite;
        $linhas=$this->consultar($sql.' LIMIT '.($limite+1).' OFFSET '.$offset,$params);
        return ['linhas'=>array_slice($linhas,0,$limite),'mais'=>count($linhas)>$limite];
    }

    /** Só IDs e agregados dos itens que correspondem aos filtros; uma linha por pedido. */
    private function pedidosBase(FiltrosRelatorios $f): array
    {
        [$base,$params,$data]=$this->base($f,true);
        return ["SELECT p.id,p.id_restaurante,MAX($data) AS momento,COUNT(i.id) AS itens_filtrados,
                    COALESCE(SUM(i.total),0) AS valor_itens
                    $base GROUP BY p.id,p.id_restaurante",$params];
    }

    public function pedidos(FiltrosRelatorios $f,bool $exportar=false): array
    {
        [$base,$params]=$this->pedidosBase($f);
        $nd=\Cardapim\Shared\Esquema::tem($this->db,'numero_dia') ? 'p.numero_dia,p.dia_operacional' : 'NULL AS numero_dia,NULL AS dia_operacional';
        $limite=$exportar?FiltrosRelatorios::MAX_EXPORTAR:FiltrosRelatorios::POR_PAGINA;
        $offset=$exportar?0:($f->pagina-1)*$limite;
        $sql="SELECT p.id,p.numero,$nd,p.cliente_nome,p.comanda_nome,p.tipo,p.origem,p.status,p.pagamento_status,
                    p.forma_pagamento,p.total,p.criado_em,p.concluido_em,p.pago_em,m.numero AS mesa,
                    a.momento,a.itens_filtrados,a.valor_itens,
                    (SELECT COALESCE(SUM(pg.valor),0) FROM pedido_pagamentos pg WHERE pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante) AS valor_registrado,
                    (SELECT GROUP_CONCAT(DISTINCT pg.forma ORDER BY pg.forma SEPARATOR ',') FROM pedido_pagamentos pg WHERE pg.id_pedido=p.id AND pg.id_restaurante=p.id_restaurante) AS formas_registradas
                FROM ($base) a JOIN pedidos p ON p.id=a.id AND p.id_restaurante=a.id_restaurante
                LEFT JOIN mesas m ON m.id=p.id_mesa AND m.id_restaurante=p.id_restaurante
                ORDER BY a.momento DESC,p.id DESC LIMIT ".($limite+1).' OFFSET '.$offset;
        $linhas=$this->consultar($sql,$params);
        return ['linhas'=>array_slice($linhas,0,$limite),'mais'=>count($linhas)>$limite];
    }

    public function resumoPedidos(FiltrosRelatorios $f): array
    {
        [$base,$params]=$this->pedidosBase($f);
        return $this->consultar("SELECT CASE WHEN p.status='concluido' THEN 'vendido' WHEN p.status='cancelado' THEN 'cancelado' ELSE 'aberto' END AS situacao,
            COUNT(*) AS pedidos,COALESCE(SUM(p.total),0) AS total
            FROM ($base) a JOIN pedidos p ON p.id=a.id AND p.id_restaurante=a.id_restaurante GROUP BY situacao",$params);
    }

    /** Detalhe histórico de qualquer tipo de pedido, sem operações de caixa. */
    public function detalhePedido(int $id): ?array
    {
        $p=(new \Cardapim\Repositories\PedidoRepository($this->db))->buscar($this->idRestaurante,$id);
        if ($p===null) return null;
        $params=[$id,$this->idRestaurante];
        $comp=\Cardapim\Shared\Esquema::tem($this->db,'complementos') ? ',i.complementos_texto' : '';
        $comp.=\Cardapim\Shared\Esquema::tem($this->db,'combos') ? ',i.combo_nome' : '';
        $user=chr(96).'user'.chr(96);
        $itens=$this->consultar("SELECT i.nome,i.quantidade,i.unidade,i.preco_unitario,i.total,i.observacao,i.criado_em,i.cancelado_em,i.motivo_cancelamento,
                    u.nome AS autor,uc.nome AS cancelado_por $comp
                FROM pedido_itens i LEFT JOIN $user u ON u.id=i.id_user AND u.id_restaurante=i.id_restaurante
                LEFT JOIN $user uc ON uc.id=i.id_user_cancelou AND uc.id_restaurante=i.id_restaurante
                WHERE i.id_pedido=? AND i.id_restaurante=? ORDER BY i.id",$params);
        $taxa=\Cardapim\Shared\Esquema::tem($this->db,'taxas_contas') ? 'pg.taxa,pg.taxa_rotulo' : "'0.00' AS taxa,NULL AS taxa_rotulo";
        $pagamentos=$this->consultar("SELECT pg.forma,pg.valor,pg.troco,$taxa,pg.criado_em,u.nome AS autor
            FROM pedido_pagamentos pg LEFT JOIN $user u ON u.id=pg.id_user AND u.id_restaurante=pg.id_restaurante
            WHERE pg.id_pedido=? AND pg.id_restaurante=? ORDER BY pg.id",$params);
        $eventos=$this->consultar("SELECT e.status,e.descricao,e.criado_em,u.nome AS autor
            FROM pedido_eventos e LEFT JOIN $user u ON u.id=e.id_user AND u.id_restaurante=e.id_restaurante
            WHERE e.id_pedido=? AND e.id_restaurante=? ORDER BY e.id",$params);
        $mesa=$this->consultar('SELECT numero,apelido FROM mesas WHERE id=? AND id_restaurante=?',[(int)($p['id_mesa']??0),$this->idRestaurante])[0]??null;
        $autor=$this->consultar("SELECT nome FROM $user WHERE id=? AND id_restaurante=?",[(int)($p['id_user']??0),$this->idRestaurante])[0]['nome']??null;
        $p['mesa']=$mesa['numero']??null;
        return ['pedido'=>$p,'itens'=>$itens,'pagamentos'=>$pagamentos,'eventos'=>$eventos,'autor'=>$autor];
    }

    /** Catálogo do próprio restaurante, inclusive produtos inativos com histórico de vendas. */
    public function sugestoes(string $busca): array
    {
        $busca=mb_substr(trim($busca),0,120);
        if (mb_strlen($busca)<2) { return []; }
        $termo=str_replace(['!','%','_'],['!!','!%','!_'],$busca);
        return $this->consultar("SELECT pr.id,pr.nome,pr.ativo,c.nome AS categoria
            FROM produtos pr LEFT JOIN categorias c ON c.id=pr.id_categoria AND c.id_restaurante=pr.id_restaurante
            WHERE pr.id_restaurante=? AND pr.nome LIKE ? ESCAPE '!'
            ORDER BY (pr.nome LIKE ? ESCAPE '!') DESC,pr.ativo DESC,pr.nome,pr.id LIMIT 20",
            [$this->idRestaurante,'%'.$termo.'%',$termo.'%']);
    }

    public function opcoes(string $produto=''): array
    {
        $r=[$this->idRestaurante];
        $produtos=$this->consultar('SELECT id,nome FROM produtos WHERE id_restaurante=? ORDER BY nome,id LIMIT 500',$r);
        if ($produto!=='' && !in_array($produto,array_map('strval',array_column($produtos,'id')),true)) {
            $produtos=array_merge($produtos,$this->consultar('SELECT id,nome FROM produtos WHERE id_restaurante=? AND id=?',[$this->idRestaurante,$produto]));
        }
        return [
            'produto'=>$produtos,
            'categoria'=>$this->consultar('SELECT id,nome FROM categorias WHERE id_restaurante=? ORDER BY nome,id LIMIT 500',$r),
            'mesa'=>$this->consultar("SELECT id,CONCAT(numero,IF(COALESCE(apelido,'')='', '', CONCAT(' - ',apelido))) AS nome FROM mesas WHERE id_restaurante=? ORDER BY numero,id LIMIT 500",$r),
            'funcionario'=>$this->consultar('SELECT id,nome FROM '.chr(96).'user'.chr(96).' WHERE id_restaurante=? ORDER BY nome,id LIMIT 500',$r),
            'origem'=>$this->consultar('SELECT DISTINCT origem AS id,origem AS nome FROM pedidos WHERE id_restaurante=? ORDER BY origem',$r),
        ];
    }
}
