<?php

/*
	@auteur : babasss
	@version originale Developpé le : 21/10/2025
	@Version : 0.2
	@firstversion : 21/10/2025
	@description : API uniquement (Free or Premium)
 */
 
class RapidgatorNetHosting
{
    private $Url;
    private $Username;
    private $Password;
    private $Token;
	private $Name;
	private $DebugMode;

    // Patterns d’erreur
    private const PREMIUM_ONLY_PATTERN         = '/You can download files up to|This file can be downloaded by premium only</i?/';
    private const DOWNLOAD_LIMIT_ERROR_PATTERN = '/You have reached your (daily|hourly) downloads limit/i';
    private const IP_BLOCKED_ERROR_PATTERN     = '/You can`t download more than 1 file at a time in free mode\./i';
    private const WAIT_PATTERN                 = '/(?:Delay between downloads must be not less than|Try again in).+/i';
	private const MAX_WAIT_TIME				   = 1800; // 30 minutes

    public function __construct($url, $username, $password, $hostinfo)
    {
		// Vérifie si "#debug" est présent à la fin du username => active le debug /tmp/rapidgator_syno.log
		if (strpos($username, '#debug') !== false) {
			$this->DebugMode = true;
			// Supprime la partie "#debug" pour garder un email valide
			$username = str_replace('#debug', '', $username);
		}
		else
		{
			$this->DebugMode = false;
		}
		
		$this->Url = $url;
        $this->Username = $username;
        $this->Password = $password;
		$this->HostInfo = $hostinfo;
		$this->Name = null;
		 
		$this->log("Construct : url => {$this->Url} | username => {$this->Username} | password => **masked** | hostinfo => ".json_encode($this->HostInfo)." | debugMode => {$this->DebugMode}");
    }

	public function Verify($ClearCookie)
	{
		return $this->Login();	
	}

    /**
     * Retourne les informations + le lien direct (après délai éventuel).
     */
    public function GetDownloadInfo()
    {
        $this->log("GetDownloadInfo : Start | url : {$this->Url}");

        $this->Login();
		
		$fileId = $this->extractFileId($this->Url);

        $info = $this->GetFileInfo($fileId);
		
		if ( $info['status'] == 'erreur' )
		{
			$this->log("GetDownloadInfo : Error from function");
			$retour_fonction = Array( DOWNLOAD_ERROR => ERR_FILE_NO_EXIST );
		}
		else
		{
			$dlData = $this->GetDownloadUrl($fileId);			
			$this->log("GetDownloadInfo : Retour => ".json_encode($dlData));
			
			if ( $dlData['status'] == 'ok' )
			{
				if (isset($dlData['response']['delay']) && (int)$dlData['response']['delay'] > 0) {
					$delay = (int)$dlData['response']['delay'];
					$this->log("GetDownloadInfo : Host imposes a delay of {$delay} seconds");
					sleep($delay);
				}
				
		        $this->log("GetDownloadInfo : Start download for {$this->Name} with url {$dlData['response']['download_url']}");

				$retour_fonction = Array(
					DOWNLOAD_FILENAME => $this->Name,
					DOWNLOAD_URL => $dlData['response']['download_url'],
					// DOWNLOAD_ISPARALLELDOWNLOAD => 1,
					// DOWNLOAD_ISQUERYAGAIN => 2
				);

			}
			else 
			{
				$this->log("GetDownloadInfo : Don't download now for reason {$dlData['response']['motif']} and wait for {$dlData['response']['wait_time']} seconds");
				
				switch ( $dlData['response']['motif'])
				{
					case 'file_for_premium':
						$retour_fonction = Array( DOWNLOAD_ERROR => ERR_REQUIRED_PREMIUM );
						break;
					case 'wait':
					case 'daily_limit':
					case 'hourly_limit':
					case 'wait_block_ip':
						$retour_fonction = Array(
							DOWNLOAD_FILENAME => $this->Name,
							DOWNLOAD_COUNT => $dlData['response']['wait_time'],
							DOWNLOAD_URL => $this->Url,
							DOWNLOAD_ISQUERYAGAIN => 1
							);
						break;
				}
			}
		}
		
		$this->log("GetDownloadInfo : End | ". json_encode($retour_fonction));
		
		return $retour_fonction;
    }

    private function Login()
    {
        $this->log("Login : Start | Attempting login with user {$this->Username}");
        $res = $this->ApiRequest("user/login", [
            'login'    => $this->Username,
            'password' => $this->Password
        ]);
		
        if (empty($res['response']['token']) || $res['status'] != 'ok') {
            // throw new Exception("Login failed: no token returned");
			$this->log("Login : End | Error : login_fail");
			$retour_fonction = LOGIN_FAIL;
        }
		else
		{
			$response = $res['response'];
			
			$this->Token = $response['token'];
			$this->log("Login : End | OK, token: {$this->Token}");
			
			if ($response["user"]["is_premium"] == true)
			{
				$retour_fonction = USER_IS_PREMIUM;
			}
			else { $retour_fonction = USER_IS_FREE; }
		}
		
		return $retour_fonction;
    }

    private function GetFileInfo($fileId)
    {
		
        $this->log("GetFileInfo : Start | Requesting file info for file ID {$fileId}");
        $res = $this->ApiRequest("file/info", [
            'token'   => $this->Token,
            'file_id' => $fileId
        ]);

        if (empty($res['response']['file']['name']) || $res['status'] != 'ok') {
            // $this->handleErrorPatterns($res);
            // throw new Exception("Unable to get file info");
			$this->log("GetFileInfo : End | ERREUR : file_not_exists");
			return Array( 'status' => $res['status'], 
							'response' => 'file_not_exists' 
						);
        }
		else 
		{
			$this->Name = $res['response']['file']['name'];
			$this->log("GetFileInfo : End | OK : {$res['response']['file']['name']}");
			return $res;
		}        
    }

    private function GetDownloadUrl($fileId)
    {
        $this->log("GetDownloadUrl : Start | Requesting download link for file ID {$fileId}");
        $res = $this->ApiRequest("file/download", [
            'token'   => $this->Token,
            'file_id' => $fileId
        ]);

		if (empty($res['response']['download_url']) || $res['status'] != 'ok') 
		{	
			$this->log("GetDownloadUrl : End | ERREUR => Not download link");
            // throw new Exception("Unable to get download URL");
        }
		else
		{
			$this->log("GetDownloadUrl : End | OK => delay : {$res['response']['delay']} | download_url : {$res['response']['download_url']}");
		}
		return $res;
    }

    /**
     * Envoie la requête API et gère les codes d’erreur
     */
    private function ApiRequest($method, $params)
    {
        $url = "https://rapidgator.net/api/v2/{$method}";
        $this->log("API Request : Start | {$url} params=" . json_encode($this->mask_param_log($params)));

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_TIMEOUT        => 30,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        if (!$response) {
            // throw new Exception("Empty response from API");
			$this->log("API Request : Empty response from API");
			$retour_fonction = Array ('status' => 'error',
									'response' => Array('motif' => 'error_API',
														'wait_time' => self::MAX_WAIT_TIME // 1 hour
														));
        }

        $json = json_decode($response, true);
        if (!isset($json['status'])) {
            // throw new Exception("Invalid API response: " . $response);
			$this->log("API Request : Invalid API response : {$response}");
			$retour_fonction = Array ('status' => 'error',
						'response' => Array('motif' => 'invalid_API_response',
											'wait_time' => self::MAX_WAIT_TIME // 1 hour
											));
        }

        if ((int)$json['status'] !== 200) {
            $details = isset($json['details']) ? $json['details'] : "";
            $this->log("API Request : API returned error status {$json['status']}, details: {$details}");
  
            // throw new Exception("API Error: {$details}");
			$retour_fonction = Array ('status' => 'error',
									  'response' => $this->handleErrorPatterns($details, "API Request"));
        }
		else
		{
			$retour_fonction = Array ('status' => 'ok',
									  'response' => $json['response']);
		}
		
		$this->log("API Request : End | Retour : ". json_encode($retour_fonction));

        return $retour_fonction;
    }

    /**
     * Inspecte les messages / détails pour repérer les erreurs connues et retourner des délais.
     */
    private function handleErrorPatterns($details, $source_log)
    {
        $msg = is_array($details) ? json_encode($details) : (string)$details;

        if (preg_match(self::PREMIUM_ONLY_PATTERN, $msg)) {
			return Array('motif' => 'file_for_premium', 'wait_time' => 'never');
			// throw new Exception("This file is for premium users only");
        }
        if (preg_match(self::DOWNLOAD_LIMIT_ERROR_PATTERN, $msg, $matches)) {
            $which = strtolower($matches[1]); // "daily" ou "hourly"
            if ($which === "daily") {
                // $wait = $this->secondsUntilMidnight();
                $wait = self::MAX_WAIT_TIME;
                $this->log("{$source_log} : Download limit (daily) reached, will wait until midnight: {$wait} seconds");
				return Array('motif' => 'daily_limit', 'wait_time' => $wait);
            } else {
                $wait = self::MAX_WAIT_TIME; // 1 heure
                $this->log("{$source_log} : Download limit (hourly) reached, will wait 1 hour");
				return Array('motif' => 'hourly_limit', 'wait_time' => $wait);
            }
            // throw new Exception("Limit reached — wait {$wait} seconds", $wait);
        }
        if (preg_match(self::IP_BLOCKED_ERROR_PATTERN, $msg)) {
            $wait = self::MAX_WAIT_TIME;
            $this->log("{$source_log} : IP Blocked error, waiting 24h ({$wait} s)");
			return Array('motif' => 'wait_block_ip', 'wait_time' => $wait);
            // throw new Exception("IP blocked — wait 24h", $wait);
        }
        if (preg_match(self::WAIT_PATTERN, $msg)) {
            $wait = self::MAX_WAIT_TIME; // 1 heure
			$this->log("{$source_log} : Wait condition detected in message: {$msg}");
            return Array('motif' => 'wait', 'wait_time' => $wait);
			// throw new Exception("Wait restriction: " . $msg);
        }
    }

    /**
     * Calcule le nombre de secondes restantes jusqu’à minuit (00:00 du lendemain).
     */
    // private function secondsUntilMidnight()
    // {
        // $now = time();
        // timestamp de demain à minuit
        // $midnight = strtotime('tomorrow midnight');
        // return max(0, $midnight - $now);
    // }

	private function extractFileId($url) {
		$pattern = '#rapidgator\.net\/file\/([a-zA-Z0-9]+)#';
		if (preg_match($pattern, $url, $matches)) {
			$fileId = $matches[1];
			// debug log (adaptable) :
			$this->log("FILE ID : {$fileId}");
			return $fileId;
		} else {
			$this->log("NO FILE ID FOUND in URL: {$url}");
			return false;
		}
	}
	
    private function log($message)
    {
		if ( $this->DebugMode )
		{
			file_put_contents("/tmp/rapidgator_syno.log", "[" . date("Y-m-d H:i:s") . "] " . $message . "\n", FILE_APPEND);
		}
    }
	
	private function mask_param_log($params)
	{
		foreach ($original as $key => $value) {
			if ($key === 'password') {
				$masked[$key] = '**masked**';
			} else {
				$masked[$key] = $value;
			}
		}	
		
		return $masked;
	}
}
