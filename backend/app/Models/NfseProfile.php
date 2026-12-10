<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuração da NFS-e Nacional por CNPJ (1.32a). Valores dos códigos conforme XSD 1.02; a escolha
 * de cada um (regime, código de serviço, ISS) é do contador.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fiscal_entity_id
 * @property string $environment
 * @property string|null $series
 * @property string|null $op_simp_nac
 * @property string|null $reg_ap_trib_sn
 * @property string $reg_esp_trib
 * @property string|null $national_service_code
 * @property string|null $municipal_service_code
 * @property string|null $service_description
 * @property string $trib_issqn
 * @property string $ret_issqn
 * @property int|null $iss_rate_bp
 * @property string|null $ibscbs_cst
 * @property string|null $ibscbs_class_trib
 * @property string|null $ibscbs_ind_final
 * @property string|null $ibscbs_ind_op
 * @property string|null $updated_by
 */
class NfseProfile extends Model
{
    use BelongsToOrganization, HasUuids;

    /** Rótulos transcritos da documentação do XSD 1.02 (TSOpSimpNac etc.). */
    public const OP_SIMP_NAC = ['1' => 'Não optante', '2' => 'Optante — MEI', '3' => 'Optante — ME/EPP'];

    public const REG_AP_TRIB_SN = ['1' => 'Tributos federais e municipal pelo SN', '2' => 'Federais pelo SN; ISSQN fora do SN', '3' => 'Federais e municipal fora do SN'];

    public const REG_ESP_TRIB = ['0' => 'Nenhum', '1' => 'Ato cooperado', '2' => 'Estimativa', '3' => 'Microempresa municipal', '4' => 'Notário ou registrador',
        '5' => 'Profissional autônomo', '6' => 'Sociedade de profissionais', '9' => 'Outros'];

    public const TRIB_ISSQN = ['1' => 'Operação tributável', '2' => 'Imunidade', '3' => 'Exportação de serviço', '4' => 'Não incidência'];

    public const RET_ISSQN = ['1' => 'Não retido', '2' => 'Retido pelo tomador', '3' => 'Retido pelo intermediário'];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['environment' => 'homologation', 'reg_esp_trib' => '0', 'trib_issqn' => '1', 'ret_issqn' => '1'];

    protected function casts(): array
    {
        return ['iss_rate_bp' => 'integer'];
    }
}
