<?php

namespace PhpXmlRpc\JsonRpc\Helper;

use PhpXmlRpc\Exception\StateErrorException;
use PhpXmlRpc\JsonRpc\Encoder;
use PhpXmlRpc\JsonRpc\PhpJsonRpc;
use PhpXmlRpc\JsonRpc\Value;
use PhpXmlRpc\Traits\CharsetEncoderAware;
use PhpXmlRpc\Traits\LoggerAware;

/**
 * @todo implement a CharsetEncoderAware trait (as soon as there is a 2nd user of Charset)
 */
class Serializer
{
    use CharsetEncoderAware;
    use LoggerAware;

    /** @var string used when serializing Value objs of type datetime, which is a feature from xml-rpc not found in json-rpc */
    protected $dateTimeFormat = 'Ymd\TH:i:s';

    /**
     * Reimplemented to make us use the correct parser type.
     *
     * @return Charset
     */
    public function getCharsetEncoder()
    {
        if (self::$charsetEncoder === null) {
            self::$charsetEncoder = Charset::instance();
        }
        return self::$charsetEncoder;
    }

    /**
     * Serialize a json-rpc Value (or xml-rpc Value) as json.
     * Moved outside the corresponding class to ease multi-serialization of xml-rpc value objects
     *
     * @param \PhpXmlRpc\Value $value
     * @param string $charsetEncoding
     * @return string
     */
    public function serializeValue($value, $charsetEncoding = '')
    {
        $val = $value->scalarVal();
        $typ = $value->scalarTyp();

        $rs = '';
        switch (@Value::$xmlrpcTypes[$typ]) {
            case 1:
                switch ($typ) {
                    case Value::$xmlrpcString:
                        $rs .= '"' . $this->getCharsetEncoder()->encodeEntities($val, null, $charsetEncoding) . '"';
                        break;
                    case Value::$xmlrpcInt:
                    case Value::$xmlrpcI4:
                    case Value::$xmlrpcI8:
                        $rs .= (int)$val;
                        break;
                    case Value::$xmlrpcDouble:
                        // add a .0 in case value is float.
                        // This helps us to carry around floats in js, and keep them separated from ints
                        $sval = strval((float)$val); // convert to string
                        // fix usage of comma, in case of eg. german locale (todo: is this still required?)
                        $sval = str_replace(',', '.', $sval);
                        if (strpos($sval, '.') !== false || strpos($sval, 'e') !== false) {
                            $rs .= $sval;
                        } else {
                            $rs .= $val . '.0';
                        }
                        break;
                    case Value::$xmlrpcBoolean:
                        $rs .= ($val ? 'true' : 'false');
                        break;
                    case Value::$xmlrpcNull:
                        $rs .= "null";
                        break;

                    case Value::$xmlrpcBase64:
                        // treat base 64 values as strings
                        $rs .= '"' . base64_encode($val) . '"';
                        break;
                    case Value::$xmlrpcDateTime:
                        // quote date as a json string.
                        // assumes date format is valid and will not break js...
                        if (is_string($val)) {
                            $rs = '"' . $this->getCharsetEncoder()->encodeEntities($val, null, $charsetEncoding) . '"';
                        } elseif (is_int($val)) {
                            $rs = '"' . date($this->dateTimeFormat, $val) . '"';
                        // DateTimeInterface is not present in php 5.4...
                        /// @todo check: will this emit a php waning on php 8.6+ if $val is bool, float, array, resource, etc?
                        } elseif (is_a($val, 'DateTimeInterface') || is_a($val, 'DateTime')) {
                            $rs = '"' . $val->format($this->dateTimeFormat) . '"';
                        } else {
                            // not really a good idea here: but what should we output anyway?
                            $this->getLogger()->warning('JSON-RPC: ' . __METHOD__ . ": the datetime Value to be serialized is of unsupported php type " . gettype($val));
                            $rs .= '"' . $val . '"';
                        }
                        break;
                    default:
                        $this->getLogger()->warning('JSON-RPC: ' . __METHOD__ . ": the Value to be serialized is of unsupported type '$typ'");
                        $rs .= "null";
                }
                break;
            case 2:
                // array
                $rs .= "[";
                $len = sizeof($val);
                if ($len) {
                    for ($i = 0; $i < $len; $i++) {
                        $rs .= $this->serializeValue($val[$i], $charsetEncoding);
                        $rs .= ",";
                    }
                    $rs = substr($rs, 0, -1) . "]";
                } else {
                    $rs .= "]";
                }
                break;
            case 3:
                // struct
                /// @todo implement json-rpc 1.0 extension for object serialization
                //if ($value->_php_class)
                //{
                //$rs.='<struct php_class="' . $this->_php_class . "\">\n";
                //}
                //else
                //{
                //}
                foreach ($val as $key2 => $val2) {
                    $rs .= ',"' . $this->getCharsetEncoder()->encodeEntities($key2, null, $charsetEncoding) . '":';
                    $rs .= $this->serializeValue($val2, $charsetEncoding);
                }
                $rs = '{' . substr($rs, 1) . '}';
                break;
            case 0:
                // let uninitialized jsonrpcval objects serialize to an empty string, as they do in xml-rpc land
                $rs = '""';
                break;
            default:
                break;
        }
        return $rs;
    }

    /**
     * @param \PhpXmlRpc\Request $req
     * @param string $charsetEncoding
     * @param mixed $id to be used only for \PhpXmlRpc\Request, as PhpXmlRpc\JsonRpc\Request do have an Id already
     * @return string
     */
    public function serializeRequest($req, $charsetEncoding = '', $id = null)
    {
        // @todo: verify if all chars are allowed for method names or can we just skip the js encoding on it?
        $result = "{\n";

        if (is_callable([$req, 'getJsonRpcVersion'])) {
            $jsonRpcVersion = $req->getJsonRpcVersion();
        } else {
            $jsonRpcVersion = PhpJsonRpc::$defaultJsonrpcVersion;
        }

        switch ($jsonRpcVersion) {
            case PhpJsonRpc::VERSION_1_0:
                break;
            case PhpJsonRpc::VERSION_2_0:
                $result .= "\"jsonrpc\": \"2.0\",\n";
                break;
            default:
                /// @todo throw
                break;
        }

        $result .= "\"method\": \"" . $this->getCharsetEncoder()->encodeEntities($req->method(), '', $charsetEncoding) . "\",\n";

        $useNamedParameters = false;
        if ($jsonRpcVersion == PhpJsonRpc::VERSION_2_0 && is_callable([$req, 'getParamName']) && $req->getNumParams() > 0) {
            $useNamedParameters = true;
            for ($i = 0; $i < $req->getNumParams(); $i++) {
                $paramName =  $req->getParamName($i);
                if (!is_string($paramName)) {
                    $useNamedParameters = false;
                    break;
                }
            }
        }

        if ($useNamedParameters) {
            $result .= "\"params\": { ";
            for ($i = 0; $i < $req->getNumParams(); $i++) {
                $p = $req->getParam($i);
                // NB: we try to force serialization as json even though the object param might be a plain xmlrpcval object.
                // This way we do not need to override addParam, aren't we lazy?
                $result .= "\n  \"" . $this->getCharsetEncoder()->encodeEntities($req->getParamName($i), null, $charsetEncoding) . "\": " . $this->serializeValue($p, $charsetEncoding) . ",";
            }
            $result = substr($result, 0, -1) . "\n}";
        } else {
            $result .= "\"params\": [ ";
            for ($i = 0; $i < $req->getNumParams(); $i++) {
                $p = $req->getParam($i);
                // NB: we try to force serialization as json even though the object param might be a plain xmlrpcval object.
                // This way we do not need to override addParam, aren't we lazy?
                $result .= "\n  " . $this->serializeValue($p, $charsetEncoding) . ",";
            }
            $result = substr($result, 0, -1) . "\n]";
        }

        if (is_callable([$req, 'id'])) {
            if ($id === null) {
                $id = $req->id();
            } elseif ($req->id() != $id) {
                $this->getLogger()->warning('JSON-RPC: ' . __METHOD__ . ": id argument differs from request id");
            }
        }

        // In json-rpc 2.0 null ids are omitted. In 1.0, they are not
        if ($id !== null || $jsonRpcVersion != PhpJsonRpc::VERSION_2_0) {
            $result .= ",\n\"id\": ";
            switch (true) {
                case $id === null:
                    $result .= 'null';
                    break;
                case is_string($id):
                    $result .= '"' . $this->getCharsetEncoder()->encodeEntities($id, '', $charsetEncoding) . '"';
                    break;
                case is_bool($id):
                    $result .= ($id ? 'true' : 'false');
                    break;
                default:
                    // integer
                    /// @todo handle specially: object, resource
                    $result .= $id;
            }
        }

        $result .= "\n}\n";

        return $result;
    }

    /**
     * Serialize a Response as json.
     * Moved outside the corresponding class to ease multi-serialization of xml-rpc response objects.
     *
     * @param \PhpXmlRpc\Response $resp
     * @param string $charsetEncoding
     * @param mixed $id to be used only for \PhpXmlRpc\Response, as PhpXmlRpc\JsonRpc\Response do have an Id already
     * @return string
     * @throws \Exception
     */
    public function serializeResponse($resp, $charsetEncoding = '', $id = null)
    {
        $jsonRpcVersion = null;
        if (is_callable([$resp, 'getJsonRpcVersion'])) {
            $jsonRpcVersion = $resp->getJsonRpcVersion();
        }
        if ($jsonRpcVersion === null) {
            $jsonRpcVersion = PhpJsonRpc::$defaultJsonrpcVersion;
        }

        $result = "{\n";

        switch ($jsonRpcVersion) {
            case PhpJsonRpc::VERSION_1_0:
                break;
            case PhpJsonRpc::VERSION_2_0:
                $result .= "\"jsonrpc\": \"2.0\",\n";
                break;
            default:
                $this->getLogger()->error("JSON-RPC: " . __METHOD__ . ": unsupported json-rpc version: '$jsonRpcVersion'");
                break;
        }

        if (is_callable([$resp, 'id'])) {
            if ($id === null) {
                $id = $resp->id();
            } elseif ($resp->id() != $id) {
                $this->getLogger()->warning('JSON-RPC: ' . __METHOD__ . ": id argument differs from response id");
            }
        }

        // NB: NULL id has different meaning in json-rpc 1.0 vs 2.0
        $result .= "\"id\": ";
        switch (true) {
            case $id === null:
                $result .= 'null';
                break;
            case is_string($id):
                $result .= '"' . $this->getCharsetEncoder()->encodeEntities($id, '', $charsetEncoding) . '"';
                break;
            case is_bool($id):
                $result .= ($id ? 'true' : 'false');
                break;
            default:
                $result .= $id;
        }
        $result .= ",\n";

        if ($resp->faultCode()) {
            // let non-ASCII response messages be tolerated by clients by encoding non ascii chars
            if ($jsonRpcVersion == PhpJsonRpc::VERSION_2_0) {
                $result .= "\"error\": { \"code\": " . $resp->faultCode() . ", \"message\": \"" . $this->getCharsetEncoder()->encodeEntities($resp->errstr, null, $charsetEncoding) . "\" }";
            } else {
                $result .= "\"error\": { \"faultCode\": " . $resp->faultCode() . ", \"faultString\": \"" . $this->getCharsetEncoder()->encodeEntities($resp->errstr, null, $charsetEncoding) . "\" },";
                $result .= "\n\"result\": null";
            }
        } else {
            $result .= "\"result\": ";
            $val = $resp->value();
            if (is_object($val) && is_a($val, 'PhpXmlRpc\Value')) {
                $result .= $this->serializeValue($val, $charsetEncoding);
            } else if (is_string($val) && $resp->valueType() == 'json') {
                $result .= $val;
            } else if ($resp->valueType() == 'phpvals') {
                $encoder = new Encoder();
                $val = $encoder->encode($val);
                $result .= $val->serialize($charsetEncoding);
            } else {
                throw new StateErrorException('cannot serialize jsonrpcresp objects whose content is native php values');
            }
            if ($jsonRpcVersion != PhpJsonRpc::VERSION_2_0) {
                $result .= ",\n\"error\": null";
            }
        }

        $result .= "\n}";

        return $result;
    }
}
