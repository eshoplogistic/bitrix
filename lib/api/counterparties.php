<?
namespace Eshoplogistic\Delivery\Api;

use \Eshoplogistic\Delivery\Helpers\Client;


class Counterparties
{

    /**
     * @param string $service
     * @return Client
     */
    private static function getHttpClient()
    {
        $apiObject = 'service/counterparties';

        $httpClient = new Client($apiObject);
        return $httpClient;
    }


    /**
     * @param string $data код службы доставки
     * @param string $mode режим выборки API (например 'counterparties' — список заказчиков ДЛ)
     * @return mixed
     */
    public static function sendExport($data = '', $mode = '')
    {
        $httpMethod = 'POST';
        $requestData = array();
        $requestData['service'] = $data;
        if ($mode !== '') {
            $requestData['mode'] = $mode;
        }
        $httpClient = self::getHttpClient();
        $deliveryRequest = $httpClient->request($httpMethod, $requestData);
        return $deliveryRequest;
    }

}
?>