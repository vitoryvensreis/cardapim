<?php

declare(strict_types=1);

namespace Cardapim\Services\Gerencia;

use Cardapim\Repositories\Gerencia\RelatoriosRepository;
use Cardapim\Shared\Numero;
use PDO;

final class RelatoriosService
{
    private readonly RelatoriosRepository $repo;
    public function __construct(PDO $db,int $restaurante)
    {
        $this->repo=new RelatoriosRepository($db,$restaurante);
    }

    public function tela(FiltrosRelatorios $f): array
    {
        return $this->repo->linhas($f)+['resumos'=>$f->f['visao']==='pedido'?$this->repo->resumoPedidos($f):$this->repo->resumo($f),'opcoes'=>$this->repo->opcoes($f->f['produto'])];
    }

    public function sugestoes(string $busca): array
    {
        return array_map(static fn(array $p):array=>[
            'id'=>(string)$p['id'],'nome'=>(string)$p['nome'],
            'categoria'=>(string)($p['categoria']??''),'ativo'=>(bool)$p['ativo'],
        ],$this->repo->sugestoes($busca));
    }

    public static function quantidade(string $valor,string $unidade): string
    {
        return Numero::decimalCampo($valor).' '.match($unidade){'kg'=>'kg','l'=>'L',default=>'un'};
    }

    public static function situacao(string $s): string
    {
        return FiltrosRelatorios::SITUACOES[$s]??$s;
    }

    public static function comanda(array $r): string
    {
        if (($r['tipo']??'')==='mesa') {
            return trim('Mesa '.($r['mesa']??'—').' / '.($r['comanda_nome']?:'Comanda #'.$r['numero']));
        }
        return ($r['tipo']??'')==='balcao'?'Balcão / '.($r['balcao_nome']?:'Comanda #'.$r['numero']):'—';
    }

    public function detalhePedido(int $id): ?array
    {
        return $this->repo->detalhePedido($id);
    }

    public static function cliente(array $p): string
    {
        $nome=trim((string)($p['cliente_nome']??''));
        if ($nome==='') $nome=trim((string)($p['comanda_nome']??''));
        if ($nome!=='') return $nome;
        return ($p['tipo']??'')==='mesa'?'Comanda sem nome':'Cliente não identificado';
    }

    public static function atendimento(array $p): string
    {
        $tipo=match($p['tipo']??'') {
            'entrega'=>'Delivery','retirada'=>'Retirada','mesa'=>'Mesa '.($p['mesa']??'—'),'balcao'=>'Balcão',default=>'Pedido',
        };
        $origem=match($p['origem']??'') {
            'cardapio'=>'Cardápio online','whatsapp'=>'WhatsApp','ifood'=>'iFood','balcao'=>'Caixa','mesa','garcom'=>'Atendimento presencial',default=>(string)($p['origem']??''),
        };
        return $tipo.($origem!==''?' · '.$origem:'');
    }

    public static function statusPedido(array $p): string
    {
        return \Cardapim\Services\Pedidos\StatusPedido::ROTULOS[$p['status']]??(string)$p['status'];
    }

    public static function formaPedido(string $forma): string
    {
        return \Cardapim\Services\Pedidos\StatusPedido::FORMAS[$forma]??\Cardapim\Services\Caixa\CaixaService::FORMAS[$forma]??($forma!==''?$forma:'Não definida');
    }

    public static function formasPedido(array $p): string
    {
        $formas=array_values(array_filter(explode(',',(string)($p['formas_registradas']??''))));
        $escolhida=(string)($p['forma_pagamento']??'');
        if (count($formas)>1 || $escolhida==='misto') {
            return $formas!==[]?'Misto: '.implode(' + ',array_map(self::formaPedido(...),$formas)):'Pagamento misto';
        }
        // O método do pedido distingue Pix pela chave/entrega, mesmo quando o lançamento é "pix".
        return self::formaPedido($escolhida!==''?$escolhida:($formas[0]??''));
    }

    public static function pagamentoPedido(array $p): string
    {
        return match($p['pagamento_status']??'') {
            'pago'=>'Pago','cancelado'=>'Cancelado','estornado'=>'Estornado',
            'pendente'=>Numero::centavos((string)($p['valor_registrado']??'0'))>0?'Parcialmente pago':'Pendente',
            default=>'Não informado',
        };
    }

    public function csv(FiltrosRelatorios $f): ?string
    {
        $r=$this->repo->linhas($f,true);
        if ($r['mais']) { return null; }
        $out=fopen('php://temp','w+');
        fwrite($out,"\xEF\xBB\xBF");
        $detalhe=$f->f['visao']==='pedido';
        $cab=['Produto / período','Situação','Quantidade','Unidade','Valor dos itens (R$)','Pedidos'];
        if ($detalhe) { $cab=['Número diário','Número único','Dia operacional','Cliente','Comanda','Atendimento','Criado em','Data do relatório','Situação','Forma de pagamento','Pagamento','Total do pedido (R$)','Valor dos itens filtrados (R$)','Valor registrado (R$)']; }
        fputcsv($out,$cab,';','"','');
        foreach ($r['linhas'] as $l) {
            if ($detalhe) {
                $row=array_map(static fn($campo)=>FiltrosRelatorios::csvSeguro((string)$campo),[
                    $l['numero_dia']??'',$l['numero'],$l['dia_operacional']??'',self::cliente($l),$l['comanda_nome']??'',
                    self::atendimento($l),$l['criado_em'],$l['momento'],self::statusPedido($l),self::formasPedido($l),
                    self::pagamentoPedido($l),Numero::dinheiroCampo((string)$l['total']),Numero::dinheiroCampo((string)$l['valor_itens']),
                    Numero::dinheiroCampo((string)$l['valor_registrado']),
                ]);
            } else {
                $row=[FiltrosRelatorios::csvSeguro((string)$l['rotulo']),self::situacao($l['situacao']),
                    Numero::decimalCampo((string)$l['quantidade']),$l['unidade'],Numero::dinheiroCampo((string)$l['total']),$l['pedidos']];
            }
            fputcsv($out,$row,';','"','');
        }
        rewind($out);$csv=stream_get_contents($out);fclose($out);
        return $csv;
    }
}
