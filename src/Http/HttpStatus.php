<?php

namespace Assegai\Core\Http;

class HttpStatus
{
  public static function createFromCode(int $code): HttpStatusCode
  {
    return match($code) {
      100 => self::createContinue(),
      200 => self::createOk(),
      201 => self::createCreated(),
      202 => self::createAccepted(),
      204 => self::createNoContent(),
      301 => self::createMovedPermanently(),
      302 => self::createFound(),
      303 => self::createSeeOther(),
      400 => self::createBadRequest(),
      401 => self::createUnauthorized(),
      403 => self::createForbidden(),
      404 => self::createNotFound(),
      405 => self::createMethodNotAllowed(),
      409 => self::createConflict(),
      500 => self::createInternalServerError(),
      501 => self::createNotImplemented(),
      307 => self::createTemporaryRedirect(),
      308 => self::createPermanentRedirect(),
      503 => self::createServiceUnavailable(),
      default => self::createCustom($code)
    };
  }

  /** @deprecated Use createFromCode() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function fromInt(int $code): HttpStatusCode
  {
    return static::createFromCode($code);
  }

  /**
   * Creates a generic status object for valid numeric codes that are not yet mapped explicitly.
   *
   * @param int $code
   * @return HttpStatusCode
   */
  public static function createCustom(int $code): HttpStatusCode
  {
    return new HttpStatusCode(
      code: $code,
      name: 'Custom Status',
      description: "Custom HTTP status code $code."
    );
  }

  /** @deprecated Use createCustom() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Custom(int $code): HttpStatusCode
  {
    return self::createCustom($code);
  }

  /**
   * This interim response indicates that everything so far is OK and that the client should continue the request,
   * or ignore the response if the request is already finished.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createContinue(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 100,
      name: 'Continue',
      description: 'This interim response indicates that everything so far is OK and that the client should continue the request, or ignore the response if the request is already finished.'
    );
  }

  /** @deprecated Use createContinue() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Continue(): HttpStatusCode
  {
    return self::createContinue();
  }

  /**
   * The request has succeeded. The meaning of the success depends on the HTTP method:
   * 
   * - `GET`: The resource has been fetched and is transmitted in the message body.
   * - `HEAD`: The representation headers are included in the response without any message body.
   * - `PUT` or `POST`: The resource describing the result of the action is transmitted in the message body.
   * - `TRACE`: The message body contains the request message as received by the server.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createOk(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 200,
      name: 'OK',
      description: 'The request has succeeded. The meaning of the success depends on the HTTP method.'
    );
  }

  /** @deprecated Use createOk() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function OK(): HttpStatusCode
  {
    return self::createOk();
  }

  /**
   * The request has succeeded and a new resource has been 
   * created as a result. This is typically the response sent 
   * after `POST` requests, or some `PUT` requests.
   * 
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createCreated(): HttpStatusCode {
    return new HttpStatusCode(
      code: 201,
      name: 'Created',
      description: 'The request has succeeded and a new resource has been created as a result. This is typically the response sent after POST requests, or some PUT requests.'
    );
  }

  /** @deprecated Use createCreated() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Created(): HttpStatusCode
  {
    return self::createCreated();
  }

  /**
   * The request has been received but not yet acted upon. It is 
   * noncommittal, since there is no way in HTTP to later send an 
   * asynchronous response indicating the outcome of the request. 
   * It is intended for cases where another process or server 
   * handles the request, or for batch processing.
   * 
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createAccepted(): HttpStatusCode {
    return new HttpStatusCode(
      code: 202,
      name: 'Accepted',
      description: 'The request has succeeded and a new resource has been created as a result. This is typically the response sent after POST requests, or some PUT requests.'
    );
  }

  /** @deprecated Use createAccepted() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Accepted(): HttpStatusCode
  {
    return self::createAccepted();
  }

  /**
   * There is no content to send for this request, but the headers may 
   * be useful. The user-agent may update its cached headers for this
   * resource with the new ones.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createNoContent(): HttpStatusCode {
    return new HttpStatusCode(
      code: 204,
      name: 'No Content',
      description: 'There is no content to send for this request, but the headers may be useful. The user-agent may update its cached headers for this resource with the new ones.'
    );
  }

  /** @deprecated Use createNoContent() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function NoContent(): HttpStatusCode
  {
    return self::createNoContent();
  }

  /**
   * The URL of the requested resource has been changed permanently.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createMovedPermanently(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 301,
      name: 'Moved Permanently',
      description: 'The URL of the requested resource has been changed permanently. The new URL is given in the response.'
    );
  }

  /** @deprecated Use createMovedPermanently() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function MovedPermanently(): HttpStatusCode
  {
    return self::createMovedPermanently();
  }

  /**
   * The URI of requested resource has been changed temporarily.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createFound(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 302,
      name: 'Found',
      description: 'The URI of requested resource has been changed temporarily. The new URI is given in the response.'
    );
  }

  /** @deprecated Use createFound() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Found(): HttpStatusCode
  {
    return self::createFound();
  }

  /**
   * Directs the client to retrieve the requested resource at another URI using GET.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createSeeOther(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 303,
      name: 'See Other',
      description: 'The server sent this response to direct the client to get the requested resource at another URI with a GET request.'
    );
  }

  /** @deprecated Use createSeeOther() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function SeeOther(): HttpStatusCode
  {
    return self::createSeeOther();
  }

  /**
   * The server could not understand the request due to invalid syntax.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createBadRequest(): HttpStatusCode {
    return new HttpStatusCode(
      code: 400,
      name: 'Bad Request',
      description: 'The server could not understand the request due to invalid syntax.'
    );
  }

  /** @deprecated Use createBadRequest() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function BadRequest(): HttpStatusCode
  {
    return self::createBadRequest();
  }

  /**
   * Although the HTTP standard specifies "unauthorized", semantically 
   * this response means "unauthenticated". That is, the client must 
   * authenticate itself to get the requested response.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createUnauthorized(): HttpStatusCode {
    return new HttpStatusCode(
      code: 401,
      name: 'Unauthorized',
      description: 'Although the HTTP standard specifies "unauthorized", semantically this response means "unauthenticated". That is, the client must authenticate itself to get the requested response.'
    );
  }

  /** @deprecated Use createUnauthorized() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Unauthorized(): HttpStatusCode
  {
    return self::createUnauthorized();
  }

  /**
   * The client does not have access rights to the content; that is, it is 
   * unauthorized, so the server is refusing to give the requested 
   * resource. Unlike 401, the client's identity is known to the server.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createForbidden(): HttpStatusCode {
    return new HttpStatusCode(
      code: 403,
      name: 'Forbidden',
      description: 'The client does not have access rights to the content; that is, it is unauthorized, so the server is refusing to give the requested resource. Unlike 401, the client\'s identity is known to the server.'
    );
  }

  /** @deprecated Use createForbidden() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Forbidden(): HttpStatusCode
  {
    return self::createForbidden();
  }

  /**
   * The server can not find the requested resource. In the browser, this 
   * means the URL is not recognized. In an API, this can also mean that 
   * the endpoint is valid but the resource itself does not exist. Servers 
   * may also send this response instead of 403 to hide the existence of a 
   * resource from an unauthorized client. This response code is probably 
   * the most famous one due to its frequent occurrence on the web.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createNotFound(): HttpStatusCode {
    return new HttpStatusCode(
      code: 404,
      name: 'Not Found',
      description: 'The server can not find the requested resource. In the browser, this means the URL is not recognized. In an API, this can also mean that the endpoint is valid but the resource itself does not exist. Servers may also send this response instead of 403 to hide the existence of a resource from an unauthorized client. This response code is probably the most famous one due to its frequent occurrence on the web.'
    );
  }

  /** @deprecated Use createNotFound() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function NotFound(): HttpStatusCode
  {
    return self::createNotFound();
  }

  /**
   * The request method is known by the server but is not supported by the 
   * target resource. For example, an API may forbid DELETE-ing a resource.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createMethodNotAllowed(): HttpStatusCode {
    return new HttpStatusCode(
      code: 405,
      name: 'Method Not Allowed',
      description: 'The request method is known by the server but is not supported by the target resource. For example, an API may forbid DELETE-ing a resource.'
    );
  }

  /** @deprecated Use createMethodNotAllowed() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function MethodNotAllowed(): HttpStatusCode
  {
    return self::createMethodNotAllowed();
  }

  /**
   * This response is sent when a request conflicts with the current state of the server.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createConflict(): HttpStatusCode {
    return new HttpStatusCode(
      code: 409,
      name: 'Conflict',
      description: 'This response is sent when a request conflicts with the current state of the server.'
    );
  }

  /** @deprecated Use createConflict() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function Conflict(): HttpStatusCode
  {
    return self::createConflict();
  }

  /**
   * The server has encountered a situation it doesn't know how to handle.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createInternalServerError(): HttpStatusCode {
    return new HttpStatusCode(
      code: 500,
      name: 'Internal Server Error',
      description: "The server has encountered a situation it doesn't know how to handle."
    );
  }

  /** @deprecated Use createInternalServerError() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function InternalServerError(): HttpStatusCode
  {
    return self::createInternalServerError();
  }

  /**
   * The request method is not supported by the server and cannot be handled. 
   * The only methods that servers are required to support (and therefore 
   * that must not return this code) are GET and HEAD.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createNotImplemented(): HttpStatusCode {
    return new HttpStatusCode(
      code: 501,
      name: 'Not Implemented',
      description: 'The request method is not supported by the server and cannot be handled. The only methods that servers are required to support (and therefore that must not return this code) are GET and HEAD.'
    );
  }

  /** @deprecated Use createNotImplemented() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function NotImplemented(): HttpStatusCode
  {
    return self::createNotImplemented();
  }

  /**
   * This error response means that the server, while working as a gateway to get a response needed to handle
   * the request, got an invalid response.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createBadGateway(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 502,
      name: 'Bad Gateway',
      description: 'This error response means that the server, while working as a gateway to get a response needed to handle the request, got an invalid response.'
    );
  }

  /** @deprecated Use createBadGateway() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function BadGateway(): HttpStatusCode
  {
    return self::createBadGateway();
  }

  /**
   * The server is not ready to handle the request. Common causes are a 
   * server that is down for maintenance or that is overloaded. Note 
   * that together with this response, a user-friendly page explaining 
   * the problem should be sent. This response should be used for temporary 
   * conditions and the Retry-After: HTTP header should, if possible, 
   * contain the estimated time before the recovery of the service. The 
   * webmaster must also take care about the caching-related headers that 
   * are sent along with this response, as these temporary condition 
   * responses should usually not be cached.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createServiceUnavailable(): HttpStatusCode {
    return new HttpStatusCode(
      code: 503,
      name: 'Service Unavailable',
      description: 'The server is not ready to handle the request. Common causes are a server that is down for ' .
        'maintenance or that is overloaded. Note that together with this response, a user-friendly page explaining ' .
        'the problem should be sent. This response should be used for temporary conditions and the Retry-After: ' .
        'HTTP header should, if possible, contain the estimated time before the recovery of the service. The ' .
        'webmaster must also take care about the caching-related headers that are sent along with this response, ' .
        'as these temporary condition responses should usually not be cached.'
    );
  }

  /** @deprecated Use createServiceUnavailable() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function ServiceUnavailable(): HttpStatusCode
  {
    return self::createServiceUnavailable();
  }

  /**
   * The client should repeat the request with another URI, preserving the original HTTP method.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createTemporaryRedirect(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 307,
      name: 'Temporary Redirect',
      description: 'The server sends this response to direct the client to get the requested resource at another URI, preserving the original HTTP method.'
    );
  }

  /** @deprecated Use createTemporaryRedirect() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function TemporaryRedirect(): HttpStatusCode
  {
    return self::createTemporaryRedirect();
  }

  /**
   * The client should use another URI permanently, preserving the original HTTP method.
   *
   * @return HttpStatusCode Returns an HttpStatusCode object.
   */
  public static function createPermanentRedirect(): HttpStatusCode
  {
    return new HttpStatusCode(
      code: 308,
      name: 'Permanent Redirect',
      description: 'This means that the resource is now permanently located at another URI, preserving the original HTTP method.'
    );
  }

  /** @deprecated Use createPermanentRedirect() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function PermanentRedirect(): HttpStatusCode
  {
    return self::createPermanentRedirect();
  }
}
