<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\sqs;

use Aws\Credentials\CredentialProvider;
use Aws\Sqs\SqsClient;
use yii\base\NotSupportedException;
use yii\queue\cli\Queue as CliQueue;
use yii\queue\serializers\JsonSerializer;
use yii\queue\serializers\SerializerInterface;

/**
 * SQS Queue.
 *
 * @phpstan-import-type Message from Payload
 *
 * @author Max Kozlovsky <kozlovskymaxim@gmail.com>
 * @author Manoj Malviya <manojm@girnarsoft.com>
 */
class Queue extends CliQueue
{
    /**
     * The SQS url.
     * @var string
     */
    public string $url = 'localhost';
    /**
     * Custom endpoint for SQS
     * @var string|null
     */
    public ?string $endpoint = null;
    /**
     * aws access key.
     * @var string|null
     */
    public ?string $key = null;
    /**
     * aws secret.
     * @var string|null
     */
    public ?string $secret = null;
    /**
     * region where queue is hosted.
     * @var string
     */
    public string $region = '';
    /**
     * API version.
     * @var string
     */
    public string $version = 'latest';
    /**
     * Message Group ID for FIFO queues.
     * @var string
     * @since 2.2.1
     */
    public string $messageGroupId = 'default';
    /**
     * @var string command class name
     * @inheritdoc
     */
    public string $commandClass = Command::class;
    /**
     * @var SerializerInterface|array<string, mixed>|string Json serializer by default.
     * @inheritdoc
     */
    public string|array|SerializerInterface $serializer = JsonSerializer::class;

    /**
     * @var SqsClient|null
     */
    private ?SqsClient $client = null;

    /**
     * Listens queue and runs each job.
     *
     * @param bool $repeat whether to continue listening when queue is empty.
     * @param int $timeout number of seconds to sleep before next iteration.
     * @return null|int exit code.
     * @internal for worker command only
     */
    public function run(bool $repeat, int $timeout = 0): ?int
    {
        return $this->runWorker(function (callable $canContinue) use ($repeat, $timeout) {
            while ($canContinue()) {
                if (($payload = $this->reserve($timeout)) !== null) {
                    if (
                        $this->handleMessage(
                            $payload->messageId,
                            $payload->body,
                            $payload->ttr,
                            $payload->attempt
                        )
                    ) {
                        $this->delete($payload);
                    }
                } elseif (!$repeat) {
                    break;
                }
            }
        });
    }

    /**
     * Gets a single message from SQS queue and sets the visibility to reserve message.
     *
     * @param int $timeout number of seconds for long polling. Must be between 0 and 20.
     * @return Payload|null
     */
    protected function reserve(int $timeout): ?Payload
    {
        $client = $this->getClient();
        // Older SDK models only expose AttributeNames for system attributes.
        $input = $client->getApi()->getOperation('ReceiveMessage')->getInput();
        $attributeKey = $input->hasMember('MessageSystemAttributeNames') ? 'MessageSystemAttributeNames' : 'AttributeNames';
        $command = $client->getCommand('ReceiveMessage', [
            'QueueUrl' => $this->url,
            $attributeKey => ['ApproximateReceiveCount'],
            'MessageAttributeNames' => ['TTR'],
            'MaxNumberOfMessages' => 1,
            'VisibilityTimeout' => $this->ttr,
            'WaitTimeSeconds' => $timeout,
        ]);
        /** @var array{Messages?: list<Message>} $response */
        $response = $client->execute($command)->toArray();

        $payload = new Payload($response);
        if (empty($payload->messages)) {
            return null;
        }

        $ttr = $payload->ttr;
        if ($ttr !== $this->ttr) {
            $this->getClient()->changeMessageVisibility([
                'QueueUrl' => $this->url,
                'ReceiptHandle' => $payload->receiptHandle,
                'VisibilityTimeout' => $ttr,
            ]);
        }

        return $payload;
    }

    /**
     * Deletes the message after successfully handling.
     *
     * @param Payload $payload
     */
    protected function delete(Payload $payload): void
    {
        $this->getClient()->deleteMessage([
            'QueueUrl' => $this->url,
            'ReceiptHandle' => $payload->receiptHandle,
        ]);
    }

    /**
     * Clears the queue.
     */
    public function clear(): void
    {
        $this->getClient()->purgeQueue([
            'QueueUrl' => $this->url,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function status($id): int
    {
        throw new NotSupportedException('Status is not supported in the driver.');
    }

    /**
     * Provides public access for `handleMessage`
     *
     * @param $id string
     * @param $message string
     * @param $ttr int
     * @param $attempt int
     * @return bool
     * @since 2.2.1
     */
    public function handle(string $id, string $message, int $ttr, int $attempt): bool
    {
        return $this->handleMessage($id, $message, $ttr, $attempt);
    }

    /**
     * @inheritdoc
     */
    protected function pushMessage(string $payload, int $ttr, int $delay, mixed $priority): int|string|null
    {
        if ($priority) {
            throw new NotSupportedException('Priority is not supported in this driver');
        }

        $request = [
            'QueueUrl' => $this->url,
            'MessageBody' => $payload,
            'DelaySeconds' => $delay,
            'MessageAttributes' => [
                'TTR' => [
                    'DataType' => 'Number',
                    'StringValue' => (string) $ttr,
                ],
            ],
        ];

        if (str_ends_with($this->url, '.fifo')) {
            $request['MessageGroupId'] = $this->messageGroupId;
            $request['MessageDeduplicationId'] = hash('sha256', $payload);
        }

        $response = $this->getClient()->sendMessage($request);
        return null === $response['MessageId'] ? null : (string)$response['MessageId'];
    }

    /**
     * @return SqsClient
     */
    protected function getClient(): SqsClient
    {
        if (null !== $this->client) {
            return $this->client;
        }

        if ($this->key !== null && $this->secret !== null) {
            $credentials = [
                'key' => $this->key,
                'secret' => $this->secret,
            ];
        } else {
            // use default provider if no key and secret passed
            //see - https://docs.aws.amazon.com/aws-sdk-php/v3/guide/guide/credentials.html#credential-profiles
            $credentials = CredentialProvider::defaultProvider();
        }

        $config = [
            'credentials' => $credentials,
            'region' => $this->region,
            'version' => $this->version,
        ];

        if (null !== $this->endpoint) {
            $config['endpoint'] = $this->endpoint;
            $config['use_path_style_endpoint'] = true;
        }

        $this->client = new SqsClient($config);
        return $this->client;
    }
}
