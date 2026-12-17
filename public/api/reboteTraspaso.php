<?php


$cliente_origen = $_POST['cliente_origen'];
$cliente_destino = $_POST['cliente_destino'];
$detalle = $_POST['detalle'];
$monto = $_POST['monto'];
$usuario = $_POST['usuario'];



$curl = curl_init();

curl_setopt_array($curl, array(
  CURLOPT_URL => 'https://ultra.sistema14.com/api/apiPagosT.php',
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_ENCODING => '',
  CURLOPT_MAXREDIRS => 10,
  CURLOPT_TIMEOUT => 0,
  CURLOPT_FOLLOWLOCATION => true,
  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
  CURLOPT_CUSTOMREQUEST => 'POST',
  CURLOPT_POSTFIELDS => array('accion' => 'insertaTraspasoCliente',
  'usuario_registra' => $_SESSION['clientes_sistema_14_cliente'], 
  'cliente_origen' => $cliente_origen,
  'cliente_destino' => $cliente_destino,
  'detalle' => $detalle,
  'monto' => $monto,
  'usuario' => $usuario,
  'clave_unica' => $_POST['clave_unica']
),
  CURLOPT_HTTPHEADER => array(
    'Cookie: PHPSESSID=oe1rmogbrrkt7ed4vr44adb2o0'
  ),
));

$response = curl_exec($curl);

curl_close($curl);
echo $response;
