<?php

namespace NotaFiscalSP\Validators;

use NotaFiscalSP\Constants\FieldData\BooleanFields;
use NotaFiscalSP\Constants\FieldData\RPSType;
use NotaFiscalSP\Constants\FieldData\Status;
use NotaFiscalSP\Constants\Requests\ComplexFieldsEnum;
use NotaFiscalSP\Constants\Requests\DetailEnum;
use NotaFiscalSP\Constants\Requests\RpsEnum;
use NotaFiscalSP\Constants\Requests\SimpleFieldsEnum;
use NotaFiscalSP\Entities\BaseInformation;
use NotaFiscalSP\Entities\Requests\NF\Rps;
use NotaFiscalSP\Exceptions\InvalidParam;
use NotaFiscalSP\Helpers\Certificate;

class RpsValidator
{
    public static function  validateRpsType($value){
        if(!in_array($value, [RPSType::RECIBO_PROVISORIO,RPSType::RECIBO_PROVENIENTE_DE_NOTA_CONJUGADA, RPSType::CUPOM])){
            $expected = RPSType::RECIBO_PROVISORIO. ', '. RPSType::RECIBO_PROVENIENTE_DE_NOTA_CONJUGADA. ' ou '.RPSType::CUPOM;
            throw new InvalidParam('TipoRps', $expected);
        }
    }

    public static function  validateRpsStatus($value){
        if(!in_array($value, [Status::NORMAL, Status::CANCELLED, Status::MISPLACED])){
            $expected = Status::NORMAL. ', '.  Status::CANCELLED. ' ou '.Status::MISPLACED;
            throw new InvalidParam('StatusRps', $expected);
        }
    }

    /**
     * Campos obrigatórios (minOccurs=1) do tpRPS no XSD v02.
     * Usa isset/'' em vez de empty() para aceitar o valor 0 (ex.: ValorIPI=0, ExigibilidadeSuspensa=0).
     */
    private static function validateLayout2RequiredFields(array $item)
    {
        $filled = function ($value) {
            return isset($value) && $value !== '' && $value !== [];
        };

        foreach ([RpsEnum::IPI_VALUE, RpsEnum::EXIGIBILITY_SUSPENDED, RpsEnum::NBS] as $field) {
            if (!$filled($item[$field] ?? null)) {
                throw new InvalidParam(' ' . $field, 'valor obrigatório no layout 2');
            }
        }

        $gpPrestacao = isset($item['gpPrestacao']) && is_array($item['gpPrestacao']) ? $item['gpPrestacao'] : [];
        if (!$filled($item[RpsEnum::PRESTATION_LOCATION_CODE] ?? null)
            && !$filled($item[RpsEnum::PRESTATION_COUNTRY_CODE] ?? null)
            && !$filled($gpPrestacao[RpsEnum::PRESTATION_LOCATION_CODE] ?? null)
            && !$filled($gpPrestacao[RpsEnum::PRESTATION_COUNTRY_CODE] ?? null)) {
            throw new InvalidParam(' cLocPrestacao/cPaisPrestacao', 'um dos dois é obrigatório no layout 2');
        }

        $ibscbs = $item[RpsEnum::IBS_CBS] ?? [];
        if (!is_array($ibscbs) || empty($ibscbs)) {
            throw new InvalidParam(' IBSCBS', 'grupo obrigatório no layout 2');
        }
        foreach (['finNFSe', 'indFinal', 'cIndOp', 'indDest'] as $field) {
            if (!$filled($ibscbs[$field] ?? null)) {
                throw new InvalidParam(' IBSCBS/' . $field, 'valor obrigatório no layout 2');
            }
        }
        if (!$filled($ibscbs['valores'][RpsEnum::TRIBUTES_GROUP][RpsEnum::G_IBS_CBS]['cClassTrib'] ?? null)) {
            throw new InvalidParam(' IBSCBS/valores/trib/gIBSCBS/cClassTrib', 'valor obrigatório no layout 2');
        }
    }

    public static function validateRps(BaseInformation $baseInformation, $rps2)
    {
        $rpsOK = [];

        $rps = !array_key_exists(0, $rps2) ? [$rps2] : $rps2 ;

        foreach ($rps as $item) {
            if ($item instanceof Rps) {
                $item = $item->toArray();
            }
            if (empty($item[SimpleFieldsEnum::IM_PROVIDER]))
                $item[SimpleFieldsEnum::IM_PROVIDER] = $baseInformation->getIm();

            if(isset($item[RpsEnum::ISS_RETENTION])){
                $item[RpsEnum::ISS_RETENTION] = $item[RpsEnum::ISS_RETENTION] ? BooleanFields::LOWER_TRUE : BooleanFields::LOWER_FALSE;
            }else{
                $item[RpsEnum::ISS_RETENTION] = BooleanFields::LOWER_FALSE;
            }

            if (isset($item[RpsEnum::ISS_RETENTION_INTERMEDIARY])) {
                $item[RpsEnum::ISS_RETENTION_INTERMEDIARY] = $item[RpsEnum::ISS_RETENTION_INTERMEDIARY]
                    ? BooleanFields::LOWER_TRUE
                    : BooleanFields::LOWER_FALSE;
            }

            $item[ComplexFieldsEnum::RPS_KEY] = true;

            // Layout 2 (Reforma Tributária): ajustar campos e assinatura
            if (method_exists($baseInformation, 'getLayoutVersion') && $baseInformation->getLayoutVersion() === 2) {
                // No layout 2 não existe ValorServicos; usar ValorInicialCobrado/ValorFinalCobrado
                if (!empty($item[RpsEnum::SERVICE_VALUE])) {
                    // mantém compatibilidade: se vier ValorServicos e não vierem os novos, usa como ValorFinalCobrado
                    if (empty($item[RpsEnum::INITIAL_CHARGED_VALUE]) && empty($item[RpsEnum::FINAL_CHARGED_VALUE])) {
                        $item[RpsEnum::FINAL_CHARGED_VALUE] = $item[RpsEnum::SERVICE_VALUE];
                    }
                    unset($item[RpsEnum::SERVICE_VALUE]);
                }
                if (empty($item[RpsEnum::INITIAL_CHARGED_VALUE]) && empty($item[RpsEnum::FINAL_CHARGED_VALUE])) {
                    throw new InvalidParam('Para layout 2 informe ValorInicialCobrado ou ValorFinalCobrado');
                }

                self::validateLayout2RequiredFields($item);
            }

            if (method_exists($baseInformation, 'getLayoutVersion') && $baseInformation->getLayoutVersion() === 2 && method_exists(Certificate::class, 'rpsSignatureStringV2')) {
                $item[DetailEnum::SIGN] = Certificate::rpsSignatureStringV2($item);
            } else {
                $item[DetailEnum::SIGN] = Certificate::rpsSignatureString($item);
            }
            $rpsOK[] = $item;
        }
        return $rpsOK;
    }
}
