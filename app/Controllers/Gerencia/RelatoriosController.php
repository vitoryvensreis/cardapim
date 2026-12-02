<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Services\Auth\Guard;
use Cardapim\Services\Gerencia\FiltrosRelatorios;
use Cardapim\Services\Gerencia\RelatoriosService;

final class RelatoriosController extends BaseGerencia
{
    public function produtos(string $slug): Response
    {
        if ($r=$this->entrar($slug)) { return $r; }
        $busca=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,120):'';
        $s=new RelatoriosService($this->db,$this->restaurante['id']);
        return Guard::semCache(Response::json(['produtos'=>$s->sugestoes($busca)]));
    }

    public function pedido(string $slug,string $id): Response
    {
        if ($r=$this->entrar($slug)) { return $r; }
        $f=FiltrosRelatorios::daRequisicao(['visao'=>'pedido']+$_GET);
        $voltar=$this->url('financeiro/relatorios').'?'.$f->query();
        $idPedido=self::id($id);
        $d=$idPedido!==null
            ? (new RelatoriosService($this->db,$this->restaurante['id']))->detalhePedido($idPedido) : null;
        // O menu compartilhado do Financeiro usa o período também na página de erro.
        return $this->tela('gerencia/financeiro/relatorio-pedido','financeiro',$d===null?'Pedido não encontrado':'Detalhes do pedido',[
            'd'=>$d,'voltar'=>$voltar,'periodo'=>$f->periodo,'abaFinanceiro'=>'relatorios',
            'pageStyles'=>['css/financeiro.css','css/relatorios.css'],
        ],$d===null?404:200);
    }

    public function index(string $slug): Response
    {
        if ($r=$this->entrar($slug)) { return $r; }
        $f=FiltrosRelatorios::daRequisicao($_GET);
        $s=new RelatoriosService($this->db,$this->restaurante['id']);
        if (($_GET['exportar']??'')==='1') {
            $csv=$s->csv($f);
            if ($csv===null) {
                return $this->voltar($this->url('financeiro/relatorios').'?'.$f->query(['pagina'=>1]),
                    'erro','A planilha ultrapassa 10 mil linhas. Reduza o período ou aplique mais filtros.');
            }
            return Guard::semCache(new Response($csv,200,[
                'Content-Type'=>'text/csv; charset=UTF-8',
                'Content-Disposition'=>'attachment; filename="relatorio-vendas-'.$f->periodo->de.'-a-'.$f->periodo->ate.'.csv"',
                'X-Content-Type-Options'=>'nosniff',
            ]));
        }
        return $this->tela('gerencia/financeiro/relatorios','financeiro','Relatórios de vendas',
            $s->tela($f)+['filtros'=>$f,'periodo'=>$f->periodo,'abaFinanceiro'=>'relatorios',
                'pageStyles'=>['css/financeiro.css','css/relatorios.css'],'pageScripts'=>['js/relatorios.js']]);
    }
}
