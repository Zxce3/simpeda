<?php

class PocketBaseClient
{
    private $baseUrl;
    private $token;
    public $lastStatus = 0;

    public function __construct($baseUrl, $token = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = $token;
    }

    private function request($method, $endpoint, $data = null)
    {
        $url = $this->baseUrl . $endpoint;
        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));

        $headers = ['Content-Type: application/json'];
        if ($data) {
            $jsonData = json_encode($data);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
            $headers[] = 'Content-Length: ' . strlen($jsonData);
        }

        if ($this->token) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastStatus = $httpCode;

        if (curl_errno($ch)) {
            throw new Exception('Request Error: ' . curl_error($ch));
        }

        curl_close($ch);

        return json_decode($response, true);
    }

    public function get($endpoint)
    {
        return $this->request('GET', $endpoint);
    }

    public function post($endpoint, $data)
    {
        return $this->request('POST', $endpoint, $data);
    }

    public function patch($endpoint, $data)
    {
        return $this->request('PATCH', $endpoint, $data);
    }

    public function delete($endpoint)
    {
        return $this->request('DELETE', $endpoint);
    }

    // $params: filter, sort, page, perPage, fields, skipTotal (see the PocketBase records API).
    public function listRecords($collection, array $params = [])
    {
        $query = $params ? '?' . http_build_query($params) : '';
        return $this->get("/api/collections/$collection/records$query");
    }

    public function createRecord($collection, $data)
    {
        return $this->post("/api/collections/$collection/records", $data);
    }

    public function updateRecord($collection, $id, $data)
    {
        return $this->patch("/api/collections/$collection/records/$id", $data);
    }

    public function deleteRecord($collection, $id)
    {
        return $this->delete("/api/collections/$collection/records/$id");
    }

    public function token()
    {
        return $this->token;
    }

    public function authWithPassword($email, $password)
    {
        $response = $this->post('/api/collections/_superusers/auth-with-password', [
            'identity' => $email,
            'password' => $password,
        ]);

        if (isset($response['token'])) {
            $this->token = $response['token'];
        } else {
            throw new Exception('Authentication failed');
        }
    }
}
?>