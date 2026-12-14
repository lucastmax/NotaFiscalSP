<?php

namespace NotaFiscalSP\Builders;

use NotaFiscalSP\Constants\Requests\ComplexFieldsEnum;
use NotaFiscalSP\Constants\Requests\DetailEnum;
use NotaFiscalSP\Constants\Requests\HeaderEnum;
use NotaFiscalSP\Constants\Requests\RpsEnum;
use NotaFiscalSP\Constants\Requests\SimpleFieldsEnum;
use NotaFiscalSP\Contracts\InputTransformer;
use NotaFiscalSP\Entities\BaseInformation;
use NotaFiscalSP\Helpers\Certificate;
use NotaFiscalSP\Helpers\General;

abstract class NfAbstract implements InputTransformer
{
    public function getDocument($information)
    {
        if (!empty($information->getCnpj())) {
            return [SimpleFieldsEnum::CNPJ => $information->getCnpj()];
        } else {
            return [SimpleFieldsEnum::CPF => $information->getCpf()];
        }
    }

    public function makeHeader(BaseInformation $information, $extraInformations)
    {
        $header = [
            '_attributes' => [
                HeaderEnum::VERSION => $information->getLayoutVersion()
            ],
        ];

        if (isset($extraInformations[HeaderEnum::CPFCNPJ_SENDER]))
            $header[HeaderEnum::CPFCNPJ_SENDER] = $this->getDocument($information);

        if (isset($extraInformations[SimpleFieldsEnum::CPF]))
            $header[HeaderEnum::CPFCNPJ] = [SimpleFieldsEnum::CPF => $extraInformations[SimpleFieldsEnum::CPF]];

        if (isset($extraInformations[HeaderEnum::CPFCNPJ]))
            $header[HeaderEnum::CPFCNPJ] = $this->getDocument($information);

        if (General::getKey($extraInformations, SimpleFieldsEnum::CNPJ))
            $header[HeaderEnum::CPFCNPJ] = [SimpleFieldsEnum::CNPJ => $extraInformations[SimpleFieldsEnum::CNPJ]];

        foreach (HeaderEnum::simpleTypes() as $field) {
            if (isset($extraInformations[$field]))
                $header[$field] = $extraInformations[$field];
        }

        if (isset($header[HeaderEnum::START_DATE]) && !isset($header[HeaderEnum::END_DATE])) {
            $header[HeaderEnum::END_DATE] = $header[HeaderEnum::START_DATE];
        }

        return [
            HeaderEnum::HEADER => $header
        ];
    }

    public function makeTaxPayerInformation($document)
    {
        $documentType = strlen(General::onlyNumbers($document) > 11) ? SimpleFieldsEnum::CNPJ : SimpleFieldsEnum::CPF;
        return [
            ComplexFieldsEnum::CNPJ_TAX_PAYER => [
                $documentType => $document
            ]
        ];
    }

    public function makeDetail(BaseInformation $information, $documents)
    {
        $detais = [];

        foreach ($documents as $document) {
            $detail = [];
            // Assinatura usada em detalhes de cancelamento

            if (isset($document[SimpleFieldsEnum::RPS_NUMBER]))
                $detail = array_merge($detail, $this->makeRpsKey($document));


            if (isset($document[SimpleFieldsEnum::NFE_NUMBER]))
                $detail = array_merge($detail, $this->makeNfeKey($document));

            foreach (DetailEnum::signedTypes() as $field) {
                if (isset($document[$field]))
                    $detail[$field] = Certificate::signItem($information, $document[$field]);
            }

            $details[] = $detail;
        }

        return [
            DetailEnum::DETAIL => $details,
        ];
    }

    private function makeRpsKey($extraInformations)
    {
        return [
            ComplexFieldsEnum::RPS_KEY => [
                SimpleFieldsEnum::IM_PROVIDER => General::getPath($extraInformations, SimpleFieldsEnum::IM_PROVIDER),
                SimpleFieldsEnum::RPS_SERIES => General::getPath($extraInformations, SimpleFieldsEnum::RPS_SERIES),
                SimpleFieldsEnum::RPS_NUMBER => General::getPath($extraInformations, SimpleFieldsEnum::RPS_NUMBER),
            ]
        ];
    }

    private function makeNfeKey($extraInformations)
    {

        $params = [
            SimpleFieldsEnum::IM_PROVIDER => General::getPath($extraInformations, SimpleFieldsEnum::IM_PROVIDER),
            SimpleFieldsEnum::NFE_NUMBER => General::getPath($extraInformations, SimpleFieldsEnum::NFE_NUMBER),
        ];


        $verificationCode = General::getPath($extraInformations, SimpleFieldsEnum::VERIFICATION_CODE);

        if ($verificationCode) {
            $params[SimpleFieldsEnum::VERIFICATION_CODE] = $verificationCode;
        }

        return [
            ComplexFieldsEnum::NFE_KEY => $params
        ];
    }

    public function makeRPS(BaseInformation $information, $rpsList)
    {
        $rpsItens = [];
        foreach ($rpsList as $extraInformations) {
            $rps = [
                DetailEnum::SIGN => Certificate::signItem($information, General::getPath($extraInformations, DetailEnum::SIGN))
            ];

            $rps = array_merge($rps, $this->makeRpsKey($extraInformations));

            foreach (RpsEnum::simpleTypes() as $field) {
                if (isset($extraInformations[$field]))
                    $rps[$field] = $extraInformations[$field];
            }

            // Campos complexos / grupos (arrays) - Layout 2

            // Taker
            $taker = $this->makeCPFCNPJTaker($extraInformations, $information);
            if($taker != null) {
                $rps[RpsEnum::CPFCNPJ_TAKER] = $taker;
            }
            
            foreach (RpsEnum::takerInformations() as $field) {
                if (isset($extraInformations[$field]))
                    $rps[$field] = $extraInformations[$field];
            }
           
            $rps[ComplexFieldsEnum::ADDRESS_TAKER] = $this->makeAddress($extraInformations);

            if (isset($extraInformations[RpsEnum::EMAIL_TAKER]))
                $rps[RpsEnum::EMAIL_TAKER] = $extraInformations[RpsEnum::EMAIL_TAKER];

            $intermediary = $this->makeCPFCNPJIntermediary($extraInformations);
            if ($intermediary !== null) {
                $rps[RpsEnum::CPFCNPJ_INTERMEDIARY] = $intermediary;
            }

            foreach ([
                RpsEnum::IM_INTERMEDIARY,
                RpsEnum::ISS_RETENTION_INTERMEDIARY,
                RpsEnum::EMAIL_INTERMEDIARY,
            ] as $field) {
                if (isset($extraInformations[$field])) {
                    $rps[$field] = $extraInformations[$field];
                }
            }

            if (isset($extraInformations[RpsEnum::DISCRIMINATION]))
                $rps[RpsEnum::DISCRIMINATION] = $extraInformations[RpsEnum::DISCRIMINATION];

            // Optional Fields (ordem do XSD: carga tributária antes de CodigoCEI)
            if (isset($extraInformations[RpsEnum::TAX_VALUE_INTERMEDIARY]) && !empty($extraInformations[RpsEnum::TAX_VALUE_INTERMEDIARY]) )
                $rps[RpsEnum::TAX_VALUE_INTERMEDIARY] = $extraInformations[RpsEnum::TAX_VALUE_INTERMEDIARY];

            if (isset($extraInformations[RpsEnum::TAX_PERCENT_INTERMEDIARY]) && !empty($extraInformations[RpsEnum::TAX_PERCENT_INTERMEDIARY]) )
                $rps[RpsEnum::TAX_PERCENT_INTERMEDIARY] = $extraInformations[RpsEnum::TAX_PERCENT_INTERMEDIARY];

            if (isset($extraInformations[RpsEnum::TAX_ORIGIN]) && !empty($extraInformations[RpsEnum::TAX_ORIGIN]) )
                $rps[RpsEnum::TAX_ORIGIN] = $extraInformations[RpsEnum::TAX_ORIGIN];

            if (isset($extraInformations[RpsEnum::CEI_CODE]) && !empty($extraInformations[RpsEnum::CEI_CODE]) )
                $rps[RpsEnum::CEI_CODE] = $extraInformations[RpsEnum::CEI_CODE];

            if (isset($extraInformations[RpsEnum::WORK_REGISTRATION]) && !empty($extraInformations[RpsEnum::WORK_REGISTRATION]))
                $rps[RpsEnum::WORK_REGISTRATION] = $extraInformations[RpsEnum::WORK_REGISTRATION];

            if (isset($extraInformations[RpsEnum::CITY_INSTALLMENT]) && !empty($extraInformations[RpsEnum::CITY_INSTALLMENT]))
                $rps[RpsEnum::CITY_INSTALLMENT] = $extraInformations[RpsEnum::CITY_INSTALLMENT];

            if (isset($extraInformations[RpsEnum::ENCAPSULATION_NUMBER]) && !empty($extraInformations[RpsEnum::ENCAPSULATION_NUMBER]))
                $rps[RpsEnum::ENCAPSULATION_NUMBER] = $extraInformations[RpsEnum::ENCAPSULATION_NUMBER];

            if (method_exists($information, 'getLayoutVersion') && $information->getLayoutVersion() === 1) {
                // campos simples adicionados no layout 2, remover da versão 1
                foreach (RpsEnum::layout2SimpleTypes() as $field) {
                    unset($rps[$field]);
                }
                foreach (RpsEnum::complexTypes() as $group) {
                    unset($rps[$group]);
                }
            }

            if (method_exists($information, 'getLayoutVersion') && $information->getLayoutVersion() === 2) {
                // campos simples adicionados no layout 2
                foreach (RpsEnum::layout2SimpleTypes() as $field) {
                    if (isset($extraInformations[$field]) && $extraInformations[$field] !== '' && $extraInformations[$field] !== null) {
                        $rps[$field] = $extraInformations[$field];
                    }
                }

                // atvEvento vem antes do grupo gpPrestacao no XSD
                if (!empty($extraInformations[RpsEnum::ACTIVITY_EVENT])) {
                    $rps[RpsEnum::ACTIVITY_EVENT] = $extraInformations[RpsEnum::ACTIVITY_EVENT];
                }

                $prestacao = isset($extraInformations['gpPrestacao']) && is_array($extraInformations['gpPrestacao'])
                    ? $extraInformations['gpPrestacao']
                    : [];
                if (isset($extraInformations[RpsEnum::PRESTATION_LOCATION_CODE]) && $extraInformations[RpsEnum::PRESTATION_LOCATION_CODE] !== null && $extraInformations[RpsEnum::PRESTATION_LOCATION_CODE] !== '') {
                    $prestacao = [RpsEnum::PRESTATION_LOCATION_CODE => $extraInformations[RpsEnum::PRESTATION_LOCATION_CODE]];
                }
                if (isset($extraInformations[RpsEnum::PRESTATION_COUNTRY_CODE]) && $extraInformations[RpsEnum::PRESTATION_COUNTRY_CODE] !== null && $extraInformations[RpsEnum::PRESTATION_COUNTRY_CODE] !== '') {
                    $prestacao = [RpsEnum::PRESTATION_COUNTRY_CODE => $extraInformations[RpsEnum::PRESTATION_COUNTRY_CODE]];
                }
                if (isset($prestacao[RpsEnum::PRESTATION_COUNTRY_CODE]) && $prestacao[RpsEnum::PRESTATION_COUNTRY_CODE] !== '') {
                    $rps[RpsEnum::PRESTATION_COUNTRY_CODE] = $prestacao[RpsEnum::PRESTATION_COUNTRY_CODE];
                } elseif (isset($prestacao[RpsEnum::PRESTATION_LOCATION_CODE]) && $prestacao[RpsEnum::PRESTATION_LOCATION_CODE] !== '') {
                    $rps[RpsEnum::PRESTATION_LOCATION_CODE] = $prestacao[RpsEnum::PRESTATION_LOCATION_CODE];
                }

                if (!empty($extraInformations[RpsEnum::IBS_CBS])) {
                    $rps[RpsEnum::IBS_CBS] = $this->orderIbsCbs($extraInformations[RpsEnum::IBS_CBS]);
                }
            }

            $rpsItens[] = $rps;
        }   

        return [
            RpsEnum::RPS => $rpsItens,
        ];
    }

    private function makeCPFCNPJTaker($extraInformations, BaseInformation $information = null)
    {
        if (isset($extraInformations[SimpleFieldsEnum::CPF]))
            return [SimpleFieldsEnum::CPF => $extraInformations[SimpleFieldsEnum::CPF]];

        if (isset($extraInformations[SimpleFieldsEnum::CNPJ]))
            return [SimpleFieldsEnum::CNPJ => $extraInformations[SimpleFieldsEnum::CNPJ]];

        // Layout 2: tomador estrangeiro (tpCPFCNPJNIF)
        if ($information !== null && $information->getLayoutVersion() === 2) {
            if (isset($extraInformations[RpsEnum::NIF_TAKER]) && $extraInformations[RpsEnum::NIF_TAKER] !== '')
                return [RpsEnum::NIF_TAKER => $extraInformations[RpsEnum::NIF_TAKER]];

            if (isset($extraInformations[RpsEnum::NAO_NIF_TAKER]) && $extraInformations[RpsEnum::NAO_NIF_TAKER] !== '')
                return [RpsEnum::NAO_NIF_TAKER => $extraInformations[RpsEnum::NAO_NIF_TAKER]];
        }

        return null;
    }

    /**
     * Ordena IBSCBS (e IBSCBS/valores) conforme a sequência do XSD v02.
     * Chaves desconhecidas são mantidas, depois das conhecidas.
     */
    private function orderIbsCbs(array $ibscbs)
    {
        if (isset($ibscbs['valores']) && is_array($ibscbs['valores'])) {
            $ibscbs['valores'] = $this->orderKeys($ibscbs['valores'], RpsEnum::valoresOrder());
        }
        return $this->orderKeys($ibscbs, RpsEnum::ibscbsOrder());
    }

    private function orderKeys(array $data, array $order)
    {
        $ordered = [];
        foreach ($order as $key) {
            if (array_key_exists($key, $data)) {
                $ordered[$key] = $data[$key];
                unset($data[$key]);
            }
        }
        return $ordered + $data;
    }

    private function makeCPFCNPJIntermediary($extraInformations)
    {
        if (!empty($extraInformations[SimpleFieldsEnum::CPF_INTERMEDIARY])) {
            return [
                SimpleFieldsEnum::CPF => $extraInformations[SimpleFieldsEnum::CPF_INTERMEDIARY]
            ];
        }

        if (!empty($extraInformations[SimpleFieldsEnum::CNPJ_INTERMEDIARY])) {
            return [
                SimpleFieldsEnum::CNPJ => $extraInformations[SimpleFieldsEnum::CNPJ_INTERMEDIARY]
            ];
        }

        return null;
    }

    private function makeAddress($extraInformations)
    {
        $address = [];
        foreach (SimpleFieldsEnum::addressFields() as $field) {
            if (isset($extraInformations[$field]))
                $address[$field] = $extraInformations[$field];
        }
        return $address;
    }
}
