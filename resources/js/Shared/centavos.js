// Arredondamento de dinheiro igual ao round($valor, 2) do PHP (10/12/2026, Kit 24 da caneta puff):
// 169,90 x 5% = 8,495 dá 8,494999... no ponto flutuante; Math.round dava 8,49 e o checkout mostrava
// R$ 161,41 no Pix, enquanto a página e o servidor (PHP arredonda com 15 dígitos) davam R$ 161,40.
// Aqui o valor em centavos passa por 15 dígitos significativos antes de arredondar, metade para longe do zero.
export const centavos = (valor) => {
    const emCentavos = Number((Number(valor) * 100).toPrecision(15));
    return (Math.sign(emCentavos) * Math.round(Math.abs(emCentavos))) / 100;
};
